[CmdletBinding(DefaultParameterSetName = 'Read')]
param(
    [Parameter(Mandatory, ParameterSetName = 'Publish')]
    [switch]$Publish,

    [Parameter(Mandatory, ParameterSetName = 'Publish')]
    [ValidatePattern('^[0-9a-f]{40}$')]
    [string]$Revision,

    [Parameter(Mandatory, ParameterSetName = 'Publish')]
    [string]$EntryFile
)

$ErrorActionPreference = 'Stop'
$repository = Split-Path -Parent $PSScriptRoot
$remoteRef = 'refs/heads/context/live'
$trackingRef = 'refs/remotes/origin/context/live'
# The reviewed seed defines which files may differ on the live branch.
$liveBaseline = 'd69002295c27bfcb55d4b413e414e6af75b5fcb1'
$protocol = 'docs/context/protocol.md'
$planning = 'docs/context/planning.md'
$development = 'docs/context/development.md'
$documents = @($protocol, $planning, $development)
$hooks = 'core.hooksPath=' + (Join-Path $repository '.githooks')
$utf8 = [Text.UTF8Encoding]::new($false, $true)

function Invoke-GitChecked([string[]]$GitArguments) {
    & git @GitArguments
    if ($LASTEXITCODE -ne 0) {
        throw "git $($GitArguments[2]) failed (exit $LASTEXITCODE)."
    }
}

function Get-LiveRevision {
    Invoke-GitChecked @('-C', $repository, 'fetch', '--no-tags', 'origin', "$($remoteRef):$trackingRef")
    $tip = Invoke-GitChecked @('-C', $repository, 'rev-parse', '--verify', "$trackingRef^{commit}")
    Invoke-GitChecked @('-C', $repository, 'merge-base', '--is-ancestor', $liveBaseline, $tip)
    $changed = Invoke-GitChecked @('-C', $repository, 'diff', '--no-renames', '--name-only', $liveBaseline, $tip)
    foreach ($path in $changed) {
        if ($path -cnotin $documents) { throw "Unexpected live branch path: $path" }
    }
    foreach ($path in $documents) {
        $item = Invoke-GitChecked @('-C', $repository, 'ls-tree', $tip, '--', $path)
        if ($item -cnotmatch '^100644 blob ') { throw "Missing or non-regular live document: $path" }
    }
    return $tip
}

function Test-Ancestor([string]$Ancestor, [string]$Tip) {
    & git -C $repository merge-base --is-ancestor $Ancestor $Tip
    if ($LASTEXITCODE -gt 1) { throw 'Unable to verify live branch ancestry.' }
    return $LASTEXITCODE -eq 0
}

if (-not $Publish) {
    $originalEncoding = [Console]::OutputEncoding
    try {
        [Console]::OutputEncoding = $utf8
        $tip = Get-LiveRevision
        Write-Output "Context revision: $tip"
        foreach ($path in $documents) {
            $blob = Invoke-GitChecked @('-C', $repository, 'rev-parse', "$($tip):$path")
            Write-Output "=== $path ($blob) ==="
            Invoke-GitChecked @('-C', $repository, 'show', "$($tip):$path")
        }
    }
    finally {
        [Console]::OutputEncoding = $originalEncoding
    }
    return
}

$entry = [IO.File]::ReadAllText((Resolve-Path -LiteralPath $EntryFile).ProviderPath, $utf8).Trim()
if ([string]::IsNullOrWhiteSpace($entry)) { throw 'Provide a reviewed development entry.' }
$tip = Get-LiveRevision
for ($attempt = 1; $attempt -le 3; $attempt++) {
    if (-not (Test-Ancestor $Revision $tip)) { throw 'Read live context again. The consumed revision is outside current live history.' }
    & git -C $repository diff --quiet $Revision $tip -- $protocol $planning
    if ($LASTEXITCODE -ne 0) { throw 'Planning or protocol changed or could not be verified. Read live context and revise the entry.' }

    $worktree = Join-Path ([IO.Path]::GetTempPath()) ('inverno-context-' + [guid]::NewGuid().ToString('N'))
    Invoke-GitChecked @('-C', $repository, '-c', $hooks, 'worktree', 'add', '--detach', $worktree, $tip)
    try {
        $statusPath = Join-Path $worktree $development
        $existing = [IO.File]::ReadAllText($statusPath, $utf8)
        $eol = if ($existing.Contains([string][char]13 + [char]10)) { [string][char]13 + [char]10 } else { [string][char]10 }
        $separator = if ($existing.EndsWith($eol)) { $eol } else { $eol + $eol }
        $normalizedEntry = $entry -replace '\r?\n', $eol
        [IO.File]::AppendAllText($statusPath, $separator + $normalizedEntry + $eol + $eol + "Planning snapshot: $Revision" + $eol, $utf8)

        Invoke-GitChecked @('-C', $worktree, 'add', '--', $development)
        $staged = @(Invoke-GitChecked @('-C', $worktree, 'diff', '--cached', '--name-only'))
        if ($staged.Count -ne 1 -or $staged[0] -cne $development) { throw 'Expected only development.md to be staged.' }
        Invoke-GitChecked @('-C', $worktree, 'diff', '--cached', '--check')
        & git -C $worktree -c $hooks commit -m 'Update Inverno development context'
        if ($LASTEXITCODE -ne 0) { throw 'Context commit failed. Verify the repository hook and Gitleaks.' }
        $published = Invoke-GitChecked @('-C', $worktree, 'rev-parse', 'HEAD')
        & git -C $worktree push origin "HEAD:$remoteRef"
        $pushSucceeded = $LASTEXITCODE -eq 0
    }
    finally {
        Invoke-GitChecked @('-C', $repository, 'worktree', 'remove', '--force', $worktree)
    }

    $remoteTip = Get-LiveRevision
    if (Test-Ancestor $published $remoteTip) {
        Write-Output "Published development entry: $published"
        return
    }
    if ($pushSucceeded) { throw 'Git accepted the push but the entry is absent from the live branch.' }
    if ($tip -eq $remoteTip -or -not (Test-Ancestor $tip $remoteTip)) {
        throw 'Push failed without a fast-forward update to reconcile. Review the Git error and live history.'
    }
    $tip = $remoteTip
}
throw 'The live branch advanced repeatedly. Check the latest context and retry.'
