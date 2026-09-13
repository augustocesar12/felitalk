param([string]$Php = 'C:\laragon\bin\php\php-8.3.30-Win32-vs16-x64\php.exe')
$ErrorActionPreference = 'Stop'
$projectPath = [IO.Path]::GetFullPath((Join-Path $PSScriptRoot '..'))
if (-not (Test-Path -LiteralPath $Php)) { throw 'Informe o caminho do PHP 8.3+ usando -Php.' }
Set-Location -LiteralPath $projectPath
& $Php artisan migrate --path=database/migrations/2026_09_06_000001_create_event_engine_tables.php --force
if ($LASTEXITCODE -ne 0) { throw 'Nao foi possivel aplicar a migracao. Inicie o MySQL do Laragon e tente novamente.' }
& $Php artisan config:clear
$existing = Get-CimInstance Win32_Process -Filter "name='php.exe'" | Where-Object { $_.CommandLine -like "*$projectPath*" -and $_.CommandLine -like '*messaging:work*' }
if ($existing) { Write-Output 'Motor ja esta em execucao.'; exit 0 }
$worker = Start-Process -FilePath $Php -ArgumentList @("`"$projectPath\artisan`"", 'messaging:work') -WorkingDirectory $projectPath -WindowStyle Hidden -PassThru -RedirectStandardOutput "$projectPath\storage\logs\event-engine.stdout.log" -RedirectStandardError "$projectPath\storage\logs\event-engine.stderr.log"
Write-Output "Motor iniciado. PID: $($worker.Id). Logs em storage/logs/event-engine.*.log."
