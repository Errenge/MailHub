param(
    [Parameter(Mandatory = $true)]
    [string]$Server,

    [Parameter(Mandatory = $true)]
    [string]$RemoteProjectDir,

    [Parameter(Mandatory = $true)]
    [string]$LocalBackupDir,

    [string]$SshKey = ""
)

$ErrorActionPreference = "Stop"

$sshArgs = @("-o", "BatchMode=yes", "-o", "ConnectTimeout=15")
if ($SshKey -ne "") {
    $sshArgs += @("-i", $SshKey)
}

New-Item -ItemType Directory -Force -Path $LocalBackupDir | Out-Null

$remoteFiles = & ssh @sshArgs $Server "cd '$RemoteProjectDir/var/backups' && ls -1 *.enc checksums-*.sha256"
if ($LASTEXITCODE -ne 0) {
    throw "Failed to list backups on $Server (ssh exit code $LASTEXITCODE)."
}

$files = @($remoteFiles | Where-Object { $_ -and $_.Trim() -ne "" })
if ($files.Count -eq 0) {
    throw "No backup files found on $Server."
}

foreach ($file in $files) {
    $name = Split-Path -Leaf $file
    $remotePath = "$RemoteProjectDir/var/backups/$name"
    & scp @sshArgs "${Server}:${remotePath}" (Join-Path $LocalBackupDir $name)
    if ($LASTEXITCODE -ne 0) {
        throw "Failed to copy $file from $Server (scp exit code $LASTEXITCODE)."
    }
}

$latestChecksums = Get-ChildItem -Path $LocalBackupDir -Filter "checksums-*.sha256" |
    Sort-Object Name -Descending |
    Select-Object -First 1
if ($null -eq $latestChecksums) {
    throw "No checksum file found in $LocalBackupDir."
}
if ($latestChecksums.Name -notmatch '^checksums-(.+)\.sha256$') {
    throw "Invalid checksum filename: $($latestChecksums.Name)"
}
$stamp = $Matches[1]
$expectedNames = @("db-$stamp.sql.enc", "attachments-$stamp.tar.gz.enc")
$checksumEntries = @{}
foreach ($line in Get-Content -Path $latestChecksums.FullName) {
    if ($line -match '^([0-9a-fA-F]{64})\s+\*?(.+)$') {
        $checksumEntries[$Matches[2].Trim()] = $Matches[1].ToLowerInvariant()
    }
}
$verified = 0
foreach ($name in $expectedNames) {
    if (-not $checksumEntries.ContainsKey($name)) {
        throw "Checksum file $($latestChecksums.Name) has no entry for $name."
    }
    $path = Join-Path $LocalBackupDir $name
    if (-not (Test-Path -Path $path)) {
        throw "Expected backup file missing after copy: $name"
    }
    $actual = (Get-FileHash -Path $path -Algorithm SHA256).Hash.ToLowerInvariant()
    if ($actual -ne $checksumEntries[$name]) {
        throw "Checksum mismatch for $name"
    }
    $verified++
}
if ($verified -ne $expectedNames.Count) {
    throw "Not all expected backup files were verified."
}

Write-Host "Copied and verified $($files.Count) file(s) to $LocalBackupDir (stamp $stamp)."
