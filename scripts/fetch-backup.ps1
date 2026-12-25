<#
.SYNOPSIS
    Downloads the latest Kintai backup to this PC (off-server copy, pulled from the PC).

.DESCRIPTION
    Calls GET <Url>/cron/run/backup-download with a cron token and saves the newest backup_*.zip in -Destination.
    - The token is read from the KINTAI_BACKUP_TOKEN environment variable only (never a parameter, never a file).
      Create it on the server with:  php scripts/create-cron-token.php --user-id=1 --job=backup-download
      It is sent in the "Authorization: Bearer" header, so it does not end up in the server logs.
    - The ETag of the last download is kept in <Destination>\.etag: when the server has nothing new it answers
      304 and nothing is downloaded ("already up to date"). Both cases tell Kintai the copy is fresh.
    - The file is downloaded to a temporary name, checked (readable ZIP containing backup.json), then renamed.
    - Only the -Keep newest backup_*.zip files are kept in the destination.
    - Exit code 0 = success (new file or already up to date), non-zero = error (temporary file removed).
    - Works on Windows PowerShell 5.1 and PowerShell 7.

    The ZIP holds personal data (database and uploads): keep the destination folder private.

.PARAMETER Url
    Base URL of the Kintai site, e.g. https://example.com

.PARAMETER Destination
    Folder where the backups are stored (created if missing).

.PARAMETER Keep
    Number of backup_*.zip files kept in the destination (default 14).

.EXAMPLE
    # One-time: store the token in a user environment variable (not in a script or a file)
    [Environment]::SetEnvironmentVariable('KINTAI_BACKUP_TOKEN', '<token>', 'User')

    # Manual run
    .\fetch-backup.ps1 -Url https://example.com -Destination D:\KintaiBackups

.EXAMPLE
    # Daily scheduled task at 04:30 (Windows PowerShell 5.1; replace powershell.exe by pwsh.exe for PowerShell 7)
    $action  = New-ScheduledTaskAction -Execute 'powershell.exe' -Argument '-NoProfile -ExecutionPolicy Bypass -File "D:\Kintai\fetch-backup.ps1" -Url https://example.com -Destination D:\KintaiBackups'
    $trigger = New-ScheduledTaskTrigger -Daily -At 4:30am
    Register-ScheduledTask -TaskName 'Kintai backup copy' -Action $action -Trigger $trigger

    # Same with schtasks
    schtasks /Create /SC DAILY /ST 04:30 /TN "Kintai backup copy" /TR "powershell.exe -NoProfile -ExecutionPolicy Bypass -File D:\Kintai\fetch-backup.ps1 -Url https://example.com -Destination D:\KintaiBackups"
#>
[CmdletBinding()]
param(
    [Parameter(Mandatory = $true)][string]$Url,
    [Parameter(Mandatory = $true)][string]$Destination,
    [int]$Keep = 14
)

$ErrorActionPreference = 'Stop'
$ProgressPreference = 'SilentlyContinue' # the progress bar makes Invoke-WebRequest much slower in 5.1

$tmpFile = $null

# First value of a header (a string in 5.1, a string[] in PowerShell 7).
function Get-HeaderValue($response, [string]$name) {
    $value = $response.Headers[$name]
    if ($null -eq $value) { return $null }
    return [string]@($value)[0]
}

try {
    $token = [Environment]::GetEnvironmentVariable('KINTAI_BACKUP_TOKEN')
    if ([string]::IsNullOrWhiteSpace($token)) {
        throw 'The KINTAI_BACKUP_TOKEN environment variable is not set (token created with: php scripts/create-cron-token.php --user-id=1 --job=backup-download).'
    }
    if ($Keep -lt 1) { throw '-Keep must be at least 1.' }
    if ($Url -notmatch '^https?://') { throw '-Url must start with http:// or https://.' }

    # Windows PowerShell 5.1 may only offer TLS 1.0/1.1 by default.
    if ($PSVersionTable.PSVersion.Major -lt 6) {
        [Net.ServicePointManager]::SecurityProtocol = [Net.ServicePointManager]::SecurityProtocol -bor [Net.SecurityProtocolType]::Tls12
    }

    if (-not (Test-Path -LiteralPath $Destination)) {
        New-Item -ItemType Directory -Path $Destination -Force | Out-Null
    }
    $Destination = (Resolve-Path -LiteralPath $Destination).ProviderPath
    $etagFile = Join-Path $Destination '.etag'

    $headers = @{ Authorization = "Bearer $token" }

    # Send If-None-Match only if the file it designates is still here (otherwise a 304 would leave us without a copy).
    if (Test-Path -LiteralPath $etagFile) {
        $knownEtag = ([IO.File]::ReadAllText($etagFile)).Trim()
        if ($knownEtag -match '^"(backup_[A-Za-z0-9_]+\.zip)-\d+"$' -and (Test-Path -LiteralPath (Join-Path $Destination $Matches[1]))) {
            $headers['If-None-Match'] = $knownEtag
        }
    }

    $tmpFile = Join-Path $Destination ('.download-' + [Guid]::NewGuid().ToString('N') + '.part')
    $endpoint = $Url.TrimEnd('/') + '/cron/run/backup-download'

    $response = $null
    try {
        $params = @{ Uri = $endpoint; Headers = $headers; OutFile = $tmpFile; PassThru = $true; TimeoutSec = 0 }
        if ($PSVersionTable.PSVersion.Major -lt 6) { $params['UseBasicParsing'] = $true }
        $response = Invoke-WebRequest @params
    } catch {
        # 5.1 and 7 both throw on a 304 (and on 4xx/5xx): read the status code from the exception.
        $status = 0
        if ($_.Exception.Response -and $_.Exception.Response.StatusCode) {
            $status = [int]$_.Exception.Response.StatusCode
        }
        if ($status -eq 304) {
            Write-Output 'Already up to date (no new backup on the server).'
            exit 0
        }
        if ($status -ne 0) {
            throw "The server answered HTTP $status ($($_.Exception.Message))."
        }
        throw
    }

    if ([int]$response.StatusCode -eq 304) {
        Write-Output 'Already up to date (no new backup on the server).'
        exit 0
    }

    # Name of the backup: X-Kintai-Backup, otherwise Content-Disposition.
    $name = Get-HeaderValue $response 'X-Kintai-Backup'
    if (-not $name) {
        $disposition = Get-HeaderValue $response 'Content-Disposition'
        if ($disposition -match 'filename="?([^";]+)"?') { $name = $Matches[1] }
    }
    # The name comes from the network: only a plain backup file name is accepted (no path).
    if (-not $name -or $name -notmatch '^backup_[A-Za-z0-9_]+\.zip$') {
        throw "Missing or unexpected backup name in the response: '$name'."
    }

    # The download must be a readable ZIP containing backup.json.
    Add-Type -AssemblyName System.IO.Compression.FileSystem
    $zip = $null
    try {
        $zip = [IO.Compression.ZipFile]::OpenRead($tmpFile)
        $found = $false
        foreach ($entry in $zip.Entries) {
            if ($entry.FullName -eq 'backup.json') { $found = $true; break }
        }
    } catch {
        throw "The downloaded file is not a readable ZIP archive ($($_.Exception.Message))."
    } finally {
        if ($zip) { $zip.Dispose() }
    }
    if (-not $found) { throw 'The downloaded archive does not contain backup.json.' }

    $final = Join-Path $Destination $name
    Move-Item -LiteralPath $tmpFile -Destination $final -Force
    $tmpFile = $null

    $etag = Get-HeaderValue $response 'ETag'
    if (-not $etag) { $etag = '"' + $name + '-' + (Get-Item -LiteralPath $final).Length + '"' }
    [IO.File]::WriteAllText($etagFile, $etag, (New-Object System.Text.UTF8Encoding($false)))

    # Retention: keep the -Keep newest backup_*.zip (names embed the date, so the name order is the age order).
    $old = @(Get-ChildItem -LiteralPath $Destination -Filter 'backup_*.zip' -File | Sort-Object Name -Descending | Select-Object -Skip $Keep)
    foreach ($file in $old) { Remove-Item -LiteralPath $file.FullName -Force }

    $sizeMb = [math]::Round((Get-Item -LiteralPath $final).Length / 1MB, 1)
    Write-Output "Backup saved: $final ($sizeMb MB). Old copies removed: $($old.Count)."
    exit 0
} catch {
    [Console]::Error.WriteLine("fetch-backup failed: $($_.Exception.Message)")
    exit 1
} finally {
    if ($tmpFile -and (Test-Path -LiteralPath $tmpFile)) {
        Remove-Item -LiteralPath $tmpFile -Force -ErrorAction SilentlyContinue
    }
}
