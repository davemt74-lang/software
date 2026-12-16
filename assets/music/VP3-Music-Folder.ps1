#requires -Version 5.1
# VP3 Music Library. Run interactively to connect. -Scan runs one scheduled pass.
# Only top-level listening masters in the selected directory are read.
[CmdletBinding()]
param([switch]$Scan, [switch]$Remove)
$ErrorActionPreference = 'Stop'
Add-Type -AssemblyName System.Net.Http

function Send-MusicRequest($Connection, $Action, $Fields = @{}, [byte[]]$Bytes = $null) {
    $handler = [Net.Http.HttpClientHandler]::new()
    $handler.AllowAutoRedirect = $false
    $handler.UseCookies = $false
    $http = [Net.Http.HttpClient]::new($handler)
    $http.Timeout = [TimeSpan]::FromMinutes(4)
    $form = [Net.Http.MultipartFormDataContent]::new()
    try {
        $http.DefaultRequestHeaders.Add('X-VP3-Music-Key', [string]$Connection.Key)
        $form.Add([Net.Http.StringContent]::new($Action), 'action')
        foreach ($field in $Fields.Keys) {
            $form.Add([Net.Http.StringContent]::new([string]$Fields[$field]), $field)
        }
        if ($null -ne $Bytes) {
            $form.Add([Net.Http.ByteArrayContent]::new($Bytes), 'chunk', 'audio.part')
        }
        $response = $http.PostAsync([uri]$Connection.Api, $form).GetAwaiter().GetResult()
        $data = $response.Content.ReadAsStringAsync().GetAwaiter().GetResult() | ConvertFrom-Json
        if (!$response.IsSuccessStatusCode -or $data.ok -ne $true) {
            $problem = [InvalidOperationException]::new("VP3 returned HTTP $([int]$response.StatusCode) for $Action.")
            $problem.Data['Status'] = [int]$response.StatusCode
            throw $problem
        }
        return $data
    } finally {
        $form.Dispose()
        $http.Dispose()
    }
}

function Get-MusicHex([byte[]]$Bytes) {
    return [BitConverter]::ToString($Bytes).Replace('-', '').ToLowerInvariant()
}

function Send-MusicFile($Connection, $File, [int]$Chunk, [long]$Limit) {
    if ($Chunk -lt 65536 -or $Chunk -gt 8388608 -or $File.Length -gt $Limit) {
        throw 'Check the file size and hosting upload limits.'
    }
    # Refuse files still held for writing. Keep this read handle until the save is confirmed.
    $stream = [IO.File]::Open($File.FullName, 'Open', 'Read', 'Read')
    $sha = [Security.Cryptography.SHA256]::Create()
    try {
        if ($stream.Length -ne $File.Length -or $stream.Length -eq 0) { throw 'File changed.' }
        $digest = Get-MusicHex $sha.ComputeHash($stream)
        $stream.Position = 0
        $hashes = [Collections.Generic.List[string]]::new()
        while ($stream.Position -lt $stream.Length) {
            $buf = [byte[]]::new([Math]::Min([long]$Chunk, $stream.Length - $stream.Position))
            if ($stream.Read($buf,0,$buf.Length) -ne $buf.Length) { throw 'Short read.' }
            $hashes.Add((Get-MusicHex $sha.ComputeHash($buf)))
        }
        $evidence = @('vp3-file-v1', $stream.Length, $Chunk, ($hashes -join [char]10)) -join [char]10
        $stamp = Get-MusicHex $sha.ComputeHash([Text.Encoding]::UTF8.GetBytes($evidence))
        $start = Send-MusicRequest $Connection start @{
            name=$File.Name; size=$stream.Length; chunk_bytes=$Chunk; fingerprint=$stamp; sha256=$digest
        }
        if ($start.complete) { return }
        $fields = @{session_id=$start.session_id; sha256=$digest}
        $stream.Position = [long]$start.received * $Chunk
        for ($i = [int]$start.received; $i -lt $hashes.Count; $i++) {
            $buf = [byte[]]::new([Math]::Min([long]$Chunk,$stream.Length - $stream.Position))
            if ($stream.Read($buf,0,$buf.Length) -ne $buf.Length) { throw 'Short read.' }
            $ack = Send-MusicRequest $Connection chunk ($fields + @{chunk_index=$i}) $buf
            if ($ack.complete) { return }
            if ($ack.received -ne $i+1) { throw 'Unexpected chunk acknowledgement.' }
        }
        $receipt = Send-MusicRequest $Connection commit $fields
        if (!$receipt.complete) { throw 'Draft save pending.' }
    } finally {
        $sha.Dispose()
        $stream.Dispose()
    }
}

function Get-MusicFiles([string]$Folder) {
    $dir = Get-Item -LiteralPath $Folder -Force
    if (!$dir.PSIsContainer -or $dir.PSProvider.Name -ne 'FileSystem') { throw 'Select a local directory.' }
    for ($parent = $dir; $parent; $parent = $parent.Parent) {
        if ($parent.Attributes -band [IO.FileAttributes]::ReparsePoint) { throw 'Choose a folder without links.' }
    }
    Get-ChildItem -LiteralPath $Folder -File | Where-Object {
        $_.Extension -in @('.mp3','.wav','.m4a','.ogg') -and
        !($_.Attributes -band [IO.FileAttributes]::ReparsePoint) -and !$_.Name.StartsWith('.')
    }
}

function Get-MusicStamp($File) {
    return "$($File.Length)|$($File.CreationTimeUtc.Ticks)|$($File.LastWriteTimeUtc.Ticks)|$($File.Name)"
}

function Save-MusicIndex($Index, $Path) {
    $tmp = "$Path.tmp"
    [IO.File]::WriteAllLines($tmp,[string[]]@($Index.Keys))
    if ([IO.File]::Exists($Path)) { [IO.File]::Replace($tmp,$Path,"$Path.bak") }
    else { [IO.File]::Move($tmp,$Path) }
}

function Invoke-MusicScan($Connection, [string]$Folder, [string]$IndexPath) {
    $limits = Send-MusicRequest $Connection probe
    $index = @{}
    # Never interpret missing local state as permission to import a whole library.
    foreach ($stamp in [IO.File]::ReadAllLines($IndexPath)) { $index[$stamp]=$true }
    try { $files = @(Get-MusicFiles $Folder) }
    catch {
        $null = Send-MusicRequest $Connection finish @{state='missing'}
        throw
    }
    $state = 'ok'
    foreach ($file in $files) {
        $stamp = Get-MusicStamp $file
        if ($index.ContainsKey($stamp) -or $file.LastWriteTimeUtc -gt [DateTime]::UtcNow.AddMinutes(-1)) { continue }
        try {
            Send-MusicFile $Connection $file $limits.chunk_bytes $limits.max_bytes
            $index[$stamp] = $true
            Save-MusicIndex $index $IndexPath
        } catch {
            if ($_.Exception.Data['Status'] -in @(401,403,423)) { throw }
            $state = 'retry'
            Write-Warning "$($file.Name) - $($_.Exception.Message)"
        }
    }
    $null = Send-MusicRequest $Connection finish @{state=$state}
}

function Remove-MusicConnection($TaskName) {
    Unregister-ScheduledTask -TaskName $TaskName -Confirm:$false
    foreach ($name in @('connection.json','index.txt','index.txt.bak','index.txt.tmp')) {
        Remove-Item -LiteralPath (Join-Path $PSScriptRoot $name) -ErrorAction SilentlyContinue
    }
}

# The test harness can load the actual scan functions without installing a task.
if ($MyInvocation.InvocationName -eq '.') { return }
[Net.ServicePointManager]::SecurityProtocol = [Net.SecurityProtocolType]::Tls12
if ($Scan -or $Remove) {
    $settings = Get-Content -Raw -LiteralPath (Join-Path $PSScriptRoot 'connection.json') | ConvertFrom-Json
    if ($settings.Task -notmatch '^VP3 Music [a-f0-9]{32}$') { throw 'Invalid VP3 task.' }
    if ($Remove) { Remove-MusicConnection $settings.Task; return }
    $secret = ConvertTo-SecureString $settings.Secret
    $connection = @{Api=$settings.Api; Key=[Net.NetworkCredential]::new('', $secret).Password}
    $log = Join-Path $PSScriptRoot 'last-scan.log'
    try {
        Invoke-MusicScan $connection $settings.Folder (Join-Path $PSScriptRoot 'index.txt') 3> $log
    } catch {
        if ($_.Exception.Data['Status'] -eq 401) { Remove-MusicConnection $settings.Task; return }
        if ($_.Exception.Data['Status'] -eq 423) { return }
        $_.Exception.Message | Set-Content -LiteralPath $log
        exit 1
    }
    return
}

try {
    Add-Type -AssemblyName System.Windows.Forms
    Write-Host 'VP3 Music Library - one folder on this Windows PC'
    $entry = Read-Host 'Paste the private code from Music Library > Map folder on computer'
    if ($entry.Trim() -notmatch '^([a-f0-9]{64}) (https://[a-z0-9.-]+(?::[0-9]+)?(?:/[a-z0-9._~-]+)*/api/music-folder-v1\.php)$') {
        throw 'Copy the entire code from the secure VP3 Music Library page.'
    }
    $connection = @{Key=$Matches[1]; Api=$Matches[2]}
    $picker = [Windows.Forms.FolderBrowserDialog]::new()
    $picker.Description = 'Choose the folder to check for new MP3, WAV, M4A and OGG files'
    if ($picker.ShowDialog() -ne 'OK') { return }
    $folder = $picker.SelectedPath
    if ($folder -notmatch '^[A-Z]:\\.+') { throw 'Choose a local folder, not a drive root or network path.' }
    $files = @(Get-MusicFiles $folder)
    $index = @{}
    if ($files.Count -and (Read-Host "Include $($files.Count) existing audio files? Type YES to include them, or Enter to skip") -cne 'YES') {
        foreach ($file in $files) { $index[(Get-MusicStamp $file)]=$true }
    }
    Write-Host "Folder: $folder"
    Write-Host "Destination: $($connection.Api)"
    Write-Host 'Register a VP3 Music task to check this folder every minute while you are signed in.'
    Write-Host 'Only top-level audio will upload as drafts. Disconnect in Music Library to stop.'
    if ((Read-Host 'Type CONNECT to enable automatic uploads') -cne 'CONNECT') { return }
    $id = [guid]::NewGuid().ToString('N')
    $root = Join-Path $env:LOCALAPPDATA "VP3\Music\$id"
    $null = New-Item -ItemType Directory -Path $root
    $scriptPath = Join-Path $root 'VP3-Music-Folder.ps1'
    Copy-Item -LiteralPath $PSCommandPath -Destination $scriptPath
    Save-MusicIndex $index (Join-Path $root 'index.txt')
    $task = "VP3 Music $id"
    $action = New-ScheduledTaskAction -Execute (Join-Path $env:SystemRoot 'System32\WindowsPowerShell\v1.0\powershell.exe') -Argument ('-NoProfile -NonInteractive -File "' + $scriptPath + '" -Scan')
    $options = New-ScheduledTaskSettingsSet -StartWhenAvailable -AllowStartIfOnBatteries -DontStopIfGoingOnBatteries -MultipleInstances IgnoreNew
    $principal = New-ScheduledTaskPrincipal -UserId ([Security.Principal.WindowsIdentity]::GetCurrent().Name) -LogonType Interactive -RunLevel Limited
    $link = Send-MusicRequest $connection pair
    if ((Read-Host "Save new drafts to '$($link.workspace)'? Type YES to start") -cne 'YES') {
        Write-Host 'No task was registered. Click Disconnect in Music Library to revoke this pairing.'
        return
    }
    $encrypted = ConvertFrom-SecureString (ConvertTo-SecureString $link.token -AsPlainText -Force)
    @{Api=$connection.Api; Folder=$folder; Secret=$encrypted; Task=$task} | ConvertTo-Json |
        Set-Content -LiteralPath (Join-Path $root 'connection.json') -Encoding UTF8
    $trigger = New-ScheduledTaskTrigger -Once -At (Get-Date).AddSeconds(10) -RepetitionInterval (New-TimeSpan -Minutes 1)
    $null = Register-ScheduledTask -TaskName $task -Trigger $trigger -Action $action -Settings $options -Principal $principal -Description 'Check your selected VP3 Music Library folder and upload new audio as drafts.'
    Write-Host "Connected to $($link.workspace). Check Music Library for the last scan."
    Write-Host "Local scan log: $root\last-scan.log"
} catch {
    Write-Warning $_.Exception.Message
    Write-Warning 'Setup did not finish. Disconnect in Music Library before trying again.'
}
$null = Read-Host 'Press Enter to close'
