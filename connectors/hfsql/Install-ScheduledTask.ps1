<#
.SYNOPSIS
    Runs the connector on a schedule (Windows Task Scheduler), as the Windows user who kept the API key with -SetKey.

      .\Install-ScheduledTask.ps1                    every 30 minutes
      .\Install-ScheduledTask.ps1 -EveryMinutes 15
      .\Install-ScheduledTask.ps1 -Remove
#>
param([int]$EveryMinutes = 30, [switch]$Remove)
$ErrorActionPreference = 'Stop'
$name = 'DivaWaste ERP connector'
$folder = Split-Path -Parent $MyInvocation.MyCommand.Path

if ($Remove) {
    Unregister-ScheduledTask -TaskName $name -Confirm:$false
    Write-Host "Task '$name' removed."
    return
}
if (-not (Test-Path (Join-Path $folder 'api-key.dat'))) { throw 'Keep the API key first: .\DivaWasteConnector.ps1 -SetKey' }

$action = New-ScheduledTaskAction -Execute 'powershell.exe' -WorkingDirectory $folder `
    -Argument ('-NoProfile -ExecutionPolicy Bypass -File "' + (Join-Path $folder 'DivaWasteConnector.ps1') + '"')
$trigger = New-ScheduledTaskTrigger -Once -At (Get-Date).AddMinutes(2) -RepetitionInterval (New-TimeSpan -Minutes $EveryMinutes)
# One run at a time; a run that hangs is stopped after two hours.
$settings = New-ScheduledTaskSettingsSet -MultipleInstances IgnoreNew -ExecutionTimeLimit (New-TimeSpan -Hours 2) -StartWhenAvailable
# The task runs as this user, even when nobody is signed in: Windows asks for the password once.
$credential = Get-Credential -UserName "$env:USERDOMAIN\$env:USERNAME" -Message 'Windows password of this user, so the task runs when nobody is signed in'
Register-ScheduledTask -TaskName $name -Action $action -Trigger $trigger -Settings $settings -User $credential.UserName `
    -Password $credential.GetNetworkCredential().Password -RunLevel Limited -Force | Out-Null
Write-Host "Task '$name' runs every $EveryMinutes minutes as $($credential.UserName). Logs: $(Join-Path $folder 'logs')"
