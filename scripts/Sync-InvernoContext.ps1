[CmdletBinding(DefaultParameterSetName = 'Read')]
param(
    [Parameter(Mandatory, ParameterSetName = 'Publish')]
    [switch]$Publish,

    [Parameter(Mandatory, ParameterSetName = 'Publish')]
    [ValidatePattern('\A[0-9a-fA-F]{40}\z')]
    [string]$Revision,

    [Parameter(Mandatory, ParameterSetName = 'Publish')]
    [string]$EntryFile
)

$ErrorActionPreference = 'Stop'
# Handle Git exit codes here, including expected nonzero results during races.
$PSNativeCommandUseErrorActionPreference = $false
$repository = Split-Path -Parent $PSScriptRoot
$remoteRef = 'refs/heads/context/live'
$trackingRef = 'refs/remotes/origin/context/live'
# The reviewed seed defines which files may differ on the live branch.
$liveBaseline = 'd69002295c27bfcb55d4b413e414e6af75b5fcb1'
$development = 'docs/context/development.md'
$documents = @(
    'docs/context/protocol.md'
    'docs/context/planning.md'
    $development
    'docs/context/studio-specification.md'
    'docs/context/technical-architecture.md'
    'docs/context/integrated-preproduction-audit.md'
    'docs/context/build-baseline.md'
)
$normative = $documents | Where-Object { $_ -cne $development }
$hooks = 'core.hooksPath=' + (Join-Path $repository '.githooks')
$utf8 = [Text.UTF8Encoding]::new($false, $true)

function Invoke-GitChecked([string[]]$GitArguments) {
    & git --no-replace-objects @GitArguments
    if ($LASTEXITCODE -ne 0) {
        throw "git $($GitArguments[2]) failed (exit $LASTEXITCODE)."
    }
}

function Get-CommitId([string]$Directory, [string]$Ref) {
    $id = @(Invoke-GitChecked @('-C', $Directory, 'rev-parse', '--verify', "$Ref^{commit}"))
    if ($id.Count -ne 1 -or $id[0] -cnotmatch '\A[0-9a-f]{40}\z') { throw "Invalid commit: $Ref" }
    return $id[0]
}

function Get-ContextBlobs([string]$Commit) {
    if ((Get-CommitId $repository $Commit) -cne $Commit) { throw 'Expected an exact commit ID.' }
    Invoke-GitChecked @('-C', $repository, 'merge-base', '--is-ancestor', $liveBaseline, $Commit)
    $changed = Invoke-GitChecked @('-C', $repository, '-c', 'core.quotePath=true', 'diff-tree',
        '-r', '--no-renames', '--name-only', $liveBaseline, $Commit)
    foreach ($path in $changed) {
        if ($path -cnotin $documents) { throw "Unexpected live branch path: $path" }
    }
    $blobs = @{}
    # A numeric object size also rules out missing blobs in an incomplete object store.
    $items = Invoke-GitChecked @('-C', $repository, 'ls-tree', '-rl', $Commit, '--', 'docs/context')
    foreach ($item in $items) {
        if ($item -cnotmatch '\A100644 blob ([0-9a-f]{40}) +[0-9]+\t(.+)\z' -or
            $Matches[2] -cnotin $documents -or $blobs.ContainsKey($Matches[2])) {
            throw "Unexpected or non-regular live document: $item"
        }
        $blobs[$Matches[2]] = $Matches[1]
    }
    if ($blobs.Count -ne $documents.Count) { throw 'Incomplete live document set.' }
    return $blobs
}

function Get-LiveSnapshot {
    # Fetch without overwriting the last known tip. Pin this fetch's result, never a shared FETCH_HEAD.
    $previous = @(Invoke-GitChecked @('-C', $repository, 'for-each-ref', '--format=%(objectname)', $trackingRef))
    $old = '0' * 40
    if ($previous.Count) {
        if ($previous.Count -ne 1 -or $previous[0] -cnotmatch '\A[0-9a-f]{40}\z') { throw 'Invalid tracking ref.' }
        $old = $previous[0]
    }
    $fetch = @(Invoke-GitChecked @('-C', $repository, 'fetch', '--porcelain', '--no-tags',
        '--no-recurse-submodules', '--refmap=', 'origin', $remoteRef))
    if ($fetch.Count -ne 1 -or $fetch[0] -cnotmatch '\A\* 0{40} ([0-9a-f]{40}) FETCH_HEAD\z') {
        throw 'Unable to pin fetched context.'
    }
    $tip = $Matches[1]
    if ($previous.Count -and -not (Test-Ancestor $old $tip)) { throw 'Live history was rewritten.' }
    $blobs = Get-ContextBlobs $tip
    Invoke-GitChecked @('-C', $repository, 'update-ref', $trackingRef, $tip, $old)
    return @{ Tip = $tip; Blobs = $blobs }
}

function Test-Ancestor([string]$Ancestor, [string]$Tip) {
    & git --no-replace-objects -C $repository merge-base --is-ancestor $Ancestor $Tip
    if ($LASTEXITCODE -notin 0, 1) { throw 'Unable to verify live branch ancestry.' }
    return $LASTEXITCODE -eq 0
}

function Test-NormativeChange([string]$From, [string]$To) {
    # Include intervening changes even if a later commit reverted them.
    $changes = Invoke-GitChecked (@('-C', $repository, 'rev-list', '--full-history', '-1', "$From..$To", '--') + $normative)
    return [bool]$changes
}

function New-PushGuard([string]$Directory) {
    # Keep this hook private to one detached worktree. Git supplies the advertised
    # old ID on stdin and the server checks that same ID when it updates the ref.
    $gitDir = Invoke-GitChecked @('-C', $Directory, 'rev-parse', '--absolute-git-dir')
    $guard = Join-Path $gitDir 'publication-hooks'
    $null = New-Item -ItemType Directory -Path $guard
    $path = Join-Path $guard 'pre-push'
    $script = @'
#!/bin/sh
set -eu
if [ "$1" = "--check" ]; then exit 0; fi
expected=$(git config --get inverno.expectedUpdate)
if ! IFS= read -r update || [ "$update" != "$expected" ] || IFS= read -r extra; then
    echo 'Refusing push: advertised update does not match the validated context tip.' >&2
    exit 1
fi
hooks=$(git config --get inverno.previousHooks)
if [ -x "$hooks/pre-push" ]; then
    printf '%s\n' "$update" > "$0.input"
    exec git -c core.hooksPath="$hooks" hook run --to-stdin="$0.input" pre-push -- "$@"
fi
'@
    [IO.File]::WriteAllText($path, $script.Replace("`r", '') + "`n", $utf8)
    if ([IO.Path]::DirectorySeparatorChar -eq '/') {
        & chmod +x $path
        if ($LASTEXITCODE) { throw 'Cannot enable the publication hook.' }
    }
    # A normal push silently skips missing or non-executable hooks.
    Invoke-GitChecked @('-C', $Directory, '-c', "core.hooksPath=$guard", 'hook', 'run', 'pre-push', '--', '--check')
    return $guard
}

if (-not $Publish) {
    $originalEncoding = [Console]::OutputEncoding
    try {
        [Console]::OutputEncoding = $utf8
        $snapshot = Get-LiveSnapshot
        $tip = $snapshot.Tip
        Write-Output "Context revision: $tip"
        foreach ($path in $documents) {
            $blob = $snapshot.Blobs[$path]
            Write-Output "=== $path ($blob) ==="
            Invoke-GitChecked @('-C', $repository, 'cat-file', 'blob', $blob)
        }
    }
    finally {
        [Console]::OutputEncoding = $originalEncoding
    }
    return
}

$entry = [IO.File]::ReadAllText((Resolve-Path -LiteralPath $EntryFile).ProviderPath, $utf8).Trim()
if ([string]::IsNullOrWhiteSpace($entry)) { throw 'Provide a reviewed development entry.' }
$Revision = $Revision.ToLowerInvariant()
$tip = (Get-LiveSnapshot).Tip
$null = Get-ContextBlobs $Revision
for ($attempt = 1; $attempt -le 3; $attempt++) {
    if (-not (Test-Ancestor $Revision $tip)) { throw 'Read live context again. The consumed revision is outside current live history.' }
    if (Test-NormativeChange $Revision $tip) { throw 'Context changed. Read live context and revise the entry.' }

    $worktree = Join-Path ([IO.Path]::GetTempPath()) ('inverno-context-' + [guid]::NewGuid().ToString('N'))
    Invoke-GitChecked @('-C', $repository, '-c', $hooks, '-c', 'core.autocrlf=false', 'worktree', 'add', '--detach', $worktree, $tip)
    try {
        $statusPath = Join-Path $worktree $development
        $existing = [IO.File]::ReadAllText($statusPath, $utf8)
        $eol = if ($existing.Contains([string][char]13 + [char]10)) { [string][char]13 + [char]10 } else { [string][char]10 }
        $separator = if ($existing.EndsWith($eol)) { $eol } else { $eol + $eol }
        $normalizedEntry = $entry -replace '\r?\n', $eol
        [IO.File]::AppendAllText($statusPath, $separator + $normalizedEntry + $eol + $eol + "Planning snapshot: $Revision" + $eol, $utf8)

        Invoke-GitChecked @('-C', $worktree, '-c', 'core.autocrlf=false', 'add', '--', $development)
        $staged = @(Invoke-GitChecked @('-C', $worktree, 'diff', '--cached', '--no-renames', '--name-only'))
        if ($staged.Count -ne 1 -or $staged[0] -cne $development) { throw 'Expected only development.md to be staged.' }
        Invoke-GitChecked @('-C', $worktree, 'diff', '--cached', '--check')
        # Git silently skips a missing/non-executable pre-commit hook. Require it explicitly.
        Invoke-GitChecked @('-C', $worktree, '-c', $hooks, 'hook', 'run', 'pre-commit')
        & git --no-replace-objects -C $worktree -c $hooks commit -m 'Update Inverno development context'
        if ($LASTEXITCODE -ne 0) { throw 'Context commit failed. Verify the repository hook and Gitleaks.' }
        $published = Get-CommitId $worktree 'HEAD'
        $parents = Invoke-GitChecked @('-C', $worktree, 'rev-list', '--parents', '-1', $published)
        if ($parents -cne "$published $tip") { throw 'Unexpected publication parent.' }
        $paths = @(Invoke-GitChecked @('-C', $worktree, 'diff-tree', '-r', '--no-renames',
            '--ignore-submodules=none', '--name-only', $tip, $published))
        if ($paths.Count -ne 1 -or $paths[0] -cne $development) { throw 'Expected only development.md in the publication commit.' }

        $previousHooks = Invoke-GitChecked @('-C', $worktree, 'rev-parse', '--path-format=absolute', '--git-path', 'hooks')
        $guard = New-PushGuard $worktree
        & git --no-replace-objects -C $worktree -c "core.hooksPath=$guard" -c "inverno.previousHooks=$previousHooks" `
            -c "inverno.expectedUpdate=$published $published $remoteRef $tip" push --no-follow-tags origin "$($published):$remoteRef"
        $pushSucceeded = $LASTEXITCODE -eq 0
    }
    finally {
        Invoke-GitChecked @('-C', $repository, 'worktree', 'remove', '--force', $worktree)
    }

    $remoteTip = (Get-LiveSnapshot).Tip
    if (Test-Ancestor $published $remoteTip) {
        Write-Output "Published development entry: $published"
        if (Test-NormativeChange $published $remoteTip) {
            Write-Warning 'Context changed after publication. Reread live context before continuing. Do not resubmit the entry.'
        }
        return
    }
    if ($pushSucceeded) { throw 'Git accepted the push but the entry is absent from the live branch.' }
    if ($tip -eq $remoteTip -or -not (Test-Ancestor $tip $remoteTip)) {
        throw 'Push failed without a fast-forward update to reconcile. Review the Git error and live history.'
    }
    $tip = $remoteTip
}
throw 'The live branch advanced repeatedly. Check the latest context and retry.'
