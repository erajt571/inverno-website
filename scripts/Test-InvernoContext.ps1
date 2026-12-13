# Run with PowerShell 7, Git and Gitleaks. All refs and test files live in a disposable directory.
$ErrorActionPreference = 'Stop'
$PSNativeCommandUseErrorActionPreference = $false
$root = Join-Path ([IO.Path]::GetTempPath()) ('inverno-test-' + [guid]::NewGuid().ToString('N'))
$bare = Join-Path $root 'remote.git'
$client = Join-Path $root 'client'
$helper = Join-Path $client 'scripts/Sync-InvernoContext.ps1'
$hooks = Join-Path $client '.githooks'
$entry = Join-Path $root 'entry.md'
$ref = 'refs/heads/context/live'
$names = 'protocol','planning','development','studio-specification','technical-architecture','integrated-preproduction-audit','build-baseline'
$dev = 'docs/context/development.md'

function Invoke-TestGit($Directory) {
    & git -C $Directory @args
    if ($LASTEXITCODE) { throw "Fixture git $args failed" }
}

function Assert-Result($Condition, $Label) {
    if (!$Condition) { throw "Failed: $Label" }
}

# Construct even symlinks and gitlinks directly in the bare repo's index, including on Windows.
function New-FixtureCommit($Parent, $Path, $Content, $Mode = '100644') {
    if ($Parent) { Invoke-TestGit $bare read-tree $Parent }
    else { Invoke-TestGit $bare read-tree --empty }
    $oid = $Parent
    if ($Mode -ne '160000') {
        $file = Join-Path $root 'blob'
        [IO.File]::WriteAllText($file, $Content)
        $oid = Invoke-TestGit $bare hash-object -w $file
    }
    Invoke-TestGit $bare update-index --add --cacheinfo "$Mode,$oid,$Path"
    $tree = Invoke-TestGit $bare write-tree
    if ($Parent) { return Invoke-TestGit $bare commit-tree $tree -p $Parent -m fixture }
    return Invoke-TestGit $bare commit-tree $tree -m fixture
}

function Get-ClientState {
    @(
        Invoke-TestGit $client symbolic-ref HEAD
        Invoke-TestGit $client rev-parse HEAD
        (Get-FileHash -LiteralPath "$client/.git/index").Hash
        (Get-FileHash -LiteralPath "$client/tracked").Hash
        Invoke-TestGit $client diff --cached --binary
        Invoke-TestGit $client diff --binary
        Invoke-TestGit $client worktree list --porcelain
    ) -join "`n"
}

function Test-Sync($Label, $Tip, $Revision = '', $Failure = '', $ExpectedTip = $Tip) {
    Invoke-TestGit $bare update-ref $ref $Tip
    $params = @{}
    if ($Revision) { $params = @{ Publish = $true; Revision = $Revision; EntryFile = $entry } }
    $output = [Collections.Generic.List[string]]::new()
    $reason = ''
    try { & $helper @params 2>&1 | ForEach-Object { $output.Add($_.ToString()) } }
    catch { $reason = $_.Exception.Message }
    $log = $output -join "`n"
    if (($Failure -and (!$reason -or "$reason`n$log" -notmatch $Failure)) -or (!$Failure -and $reason)) {
        throw "$Label expected '$Failure', got '$reason'`n$log"
    }
    $remote = Invoke-TestGit $bare rev-parse $ref
    if (!$Failure -and $Revision) {
        Assert-Result ($log.Contains("Published development entry: $remote")) 'confirmed commit'
        Assert-Result ((Invoke-TestGit $bare rev-parse "$remote^") -ceq $ExpectedTip) 'correct parent'
        Assert-Result (((Invoke-TestGit $bare diff --name-only $ExpectedTip $remote) -join ',') -ceq $dev) 'only development'
        $body = (Invoke-TestGit $bare show "$($remote):$dev") -join "`n"
        $prior = (Invoke-TestGit $bare show "$($ExpectedTip):$dev") -join "`n"
        Assert-Result ($prior.EndsWith('concurrent') -and $body -ceq "$prior`n`nour entry`n`nPlanning snapshot: $Revision") 'both entries exactly once'
    } else {
        Assert-Result ($remote -ceq $ExpectedTip) 'remote unchanged except simulated writers'
        Assert-Result (!$log.Contains('Published development entry:')) 'no false confirmation'
    }
    Assert-Result ((Get-ClientState) -ceq $initial) 'branch, HEAD, index, staged/unstaged edits and worktrees preserved'
    Write-Host "PASS $Label"
    return $log
}

# At pre-push the receiving Git has already advertised the old tip. Advance it from a queue
# of prebuilt commits to exercise real ref-lock failures and the helper's retry loop.
function Set-PushRace([string[]]$Commits) {
    [IO.File]::WriteAllLines("$root/queue", $Commits)
    $script = @'
#!/bin/sh
unset $(git rev-parse --local-env-vars)
queue="$2/../queue"
test -s "$queue" || exit 0
next=$(head -n 1 "$queue" | tr -d '\r')
sed -i '1d' "$queue" || exit 1
git --git-dir="$2" update-ref refs/heads/context/live "$next"
'@
    [IO.File]::WriteAllText("$hooks/pre-push", $script.Replace("`r", ''))
    if (!$IsWindows) { chmod +x "$hooks/pre-push" }
}

$originalPath = $env:PATH
try {
    $null = Get-Command gitleaks -CommandType Application
    $null = New-Item -ItemType Directory -Path $root, $client, $hooks, "$client/scripts"
    Invoke-TestGit $root init -q --bare $bare
    Invoke-TestGit $client init -q -b active
    foreach ($dir in $bare, $client) {
        Invoke-TestGit $dir config user.name Fixture
        Invoke-TestGit $dir config user.email fixture@example.invalid
        Invoke-TestGit $dir config commit.gpgSign false
        Invoke-TestGit $dir config core.autocrlf false
    }
    Invoke-TestGit $client remote add origin $bare
    [IO.File]::WriteAllText("$client/tracked", 'initial')
    Invoke-TestGit $client add tracked
    Invoke-TestGit $client commit -q -m initial
    [IO.File]::WriteAllText("$client/tracked", 'staged')
    Invoke-TestGit $client add tracked
    [IO.File]::WriteAllText("$client/tracked", 'unstaged')
    $initial = Get-ClientState
    Invoke-TestGit $client config core.hooksPath $hooks
    Copy-Item -LiteralPath "$PSScriptRoot/../.githooks/pre-commit" -Destination $hooks
    [IO.File]::WriteAllText($entry, 'our entry')
    $base = $null
    foreach ($name in $names) {
        $base = New-FixtureCommit $base "docs/context/$name.md" "$name`n"
        if ($name -eq 'development') { $seed = $base }
    }
    $source = [IO.File]::ReadAllText("$PSScriptRoot/Sync-InvernoContext.ps1")
    [IO.File]::WriteAllText($helper, $source.Replace('d69002295c27bfcb55d4b413e414e6af75b5fcb1', $seed))

    $incomplete = Invoke-TestGit $bare rev-parse "$base^"
    $null = Test-Sync 'reject missing baseline' $incomplete '' 'Incomplete live document set'
    $read = Test-Sync 'read' $base
    $expected = @("Context revision: $base")
    foreach ($name in $names) {
        $path = "docs/context/$name.md"
        $blob = Invoke-TestGit $bare rev-parse "$($base):$path"
        $expected += "=== $path ($blob) ===", $name
    }
    Assert-Result ($read -ceq ($expected -join "`n")) 'seven exact headers, hashes and bodies'
    Write-Host 'PASS pinned contents and blob IDs'
    $baseline = 'docs/context/build-baseline.md'
    foreach ($path in 'stray', 'docs/context/extra.md', 'docs/context/Planning.md') {
        $bad = New-FixtureCommit $base $path stray
        $null = Test-Sync "reject $path" $bad '' 'Unexpected live branch path'
    }
    foreach ($mode in '120000','100755','160000') {
        $bad = New-FixtureCommit $base $baseline invalid $mode
        $null = Test-Sync "reject $mode" $bad '' 'Incomplete|non-regular'
    }
    $other = New-FixtureCommit $null unrelated other
    Invoke-TestGit $client fetch -q origin $other
    $null = Test-Sync 'unrelated history' $base $other 'merge-base failed'
    $null = Test-Sync 'non-commit object' $base $blob 'rev-parse failed'
    $null = Test-Sync 'unknown commit' $base ('f' * 40) 'rev-parse failed'
    $null = Test-Sync 'malformed ID' $base 'HEAD' 'validate'
    $null = Test-Sync 'incomplete consumed ancestor' $base $seed 'Incomplete'
    Invoke-TestGit $client remote set-url origin "$root/missing"
    $null = Test-Sync 'fetch unavailable, cached ref present' $base $base 'fetch failed'
    Invoke-TestGit $client remote set-url origin $bare
    Invoke-TestGit $client remote set-url --push origin "$root/missing"
    $null = Test-Sync 'failed push' $base $base 'Push failed without'
    Invoke-TestGit $client remote set-url --push origin $bare
    [IO.File]::WriteAllText($entry, ('ghp_' + [guid]::NewGuid().ToString('N') + 'a1B2'))
    $null = Test-Sync 'Gitleaks rejects synthetic token' $base $base 'leaks found'
    [IO.File]::WriteAllText($entry, 'our entry')
    try {
        $scanner = Split-Path (Get-Command gitleaks -CommandType Application).Source
        $env:PATH = ($originalPath.Split([IO.Path]::PathSeparator) | Where-Object { $_ -ne $scanner }) -join [IO.Path]::PathSeparator
        $null = Test-Sync 'Gitleaks missing' $base $base 'Install Gitleaks'
    } finally { $env:PATH = $originalPath }

    $tip = $base
    foreach ($name in $names | Where-Object { $_ -ne 'development' }) {
        $next = New-FixtureCommit $tip "docs/context/$name.md" changed
        $null = Test-Sync "reject stale $name only" $next $tip 'Context changed'
        $tip = $next
    }
    $null = Test-Sync 'rewritten live ref' $base '' 'history was rewritten'
    $next = New-FixtureCommit $tip $baseline updated
    Set-PushRace $next
    $null = Test-Sync 'baseline change during push' $tip $tip 'Context changed' $next
    $tip = $next
    $queue = @()
    $entries = "development`n"
    foreach ($n in 1..3) {
        $entries += "writer $n`n"
        $next = New-FixtureCommit $next $dev $entries
        $queue += $next
    }
    Set-PushRace $queue
    $null = Test-Sync 'three attempts exhausted' $tip $tip 'advanced repeatedly' $next
    $tip = $next
    $next = New-FixtureCommit $tip $dev ($entries + "concurrent`n")
    Set-PushRace $next
    $null = Test-Sync 'concurrent append and verified remote publication' $tip $tip '' $next
    Write-Host 'PASS client preservation and worktree cleanup after every case'
}
finally {
    $env:PATH = $originalPath
    if ((Test-Path -LiteralPath $root) -and
        (Resolve-Path -LiteralPath $root).ProviderPath -ceq [IO.Path]::GetFullPath($root) -and
        (Split-Path -Leaf $root) -cmatch '^inverno-test-[a-f0-9]{32}$') {
        Remove-Item -LiteralPath $root -Recurse -Force
    }
}
