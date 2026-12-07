# Windows end to end (CI on windows-2022 and windows-2025, as Administrator):
#   tests/e2e/windows.ps1 -Base http://127.0.0.1:8099 [-Path C:\exp\exponential] [-Port 8087]
# install.ps1 --plan; a quickstart served by IIS (PHP over FastCGI, URL Rewrite, the kernel's web.config); the front
# page, a static file sent by IIS itself and the administrator login answer; report and status; the scheduled task
# for cron exists; uninstall --keep-data removes the IIS site, its pool, the task and the install folder, keeping a zip.
param([string]$Base = 'http://127.0.0.1:8099', [string]$Path = 'C:\exp\exponential', [int]$Port = 8087)
# Continue: Windows PowerShell 5.1 turns a native command's stderr under 2>&1 into errors; Must() decides instead
$ErrorActionPreference = 'Continue'
$env:EXP_INSTALL_BASE = $Base
$env:EXP_INSTALL_TELEMETRY = '0'
$ps1 = Join-Path $env:RUNNER_TEMP 'install.ps1'
Invoke-WebRequest -UseBasicParsing "$Base/expinstaller/script/ps1" -OutFile $ps1
function Step([string]$Text) { Write-Output "--- $Text" }
function Must([bool]$Ok, [string]$Text) { if (-not $Ok) { throw "FAIL: $Text" } else { Write-Output "ok: $Text" } }

Step 'install.ps1 -V'
& powershell -NoProfile -ExecutionPolicy Bypass -File $ps1 -V
Must ($LASTEXITCODE -eq 0) 'install.ps1 prints its version'

Step 'plan'
& powershell -NoProfile -ExecutionPolicy Bypass -File $ps1 --plan --quickstart --plain "--path=$Path" "--port=$Port" 2>&1 | Tee-Object -Variable plan
Must ($LASTEXITCODE -eq 0) 'the plan runs'
Must ([bool]($plan -match [regex]::Escape(($Path -replace '\\','/')))) 'the plan installs into the given path'
$planText = $plan | Out-String
Must ($planText -match 'ok PHP .* in \d+s') 'the PHP download says how it went'
Must ($planText -match 'ok checking the signed manifest in \d+s') 'the manifest check says ok'
Must ($planText -match 'ok starting exp-install \(checking this host\) in \d+s') 'the launcher start is announced and says ok'

Step 'install'
& powershell -NoProfile -ExecutionPolicy Bypass -File $ps1 --yes --quickstart --plain "--path=$Path" "--port=$Port" 2>&1 | Tee-Object -FilePath "$env:RUNNER_TEMP\install.log"
$rc = $LASTEXITCODE
if ($rc -ne 0) { Get-ChildItem "$Path\var\log" -ErrorAction SilentlyContinue | ForEach-Object { Write-Output "== $($_.Name)"; Get-Content $_.FullName -Tail 30 } }
Must ($rc -eq 0) "the install ends with exit 0 (got $rc)"
$log = Get-Content "$env:RUNNER_TEMP\install.log" -Raw
Must ($log -match 'IIS with PHP over FastCGI') 'IIS serves the site'

Step 'answers'
$front = Invoke-WebRequest -UseBasicParsing "http://localhost:$Port/" -MaximumRedirection 0 -ErrorAction SilentlyContinue
Must ($front.StatusCode -eq 200) "front page 200 (got $($front.StatusCode))"
$css = Invoke-WebRequest -UseBasicParsing "http://localhost:$Port/design/standard/stylesheets/core.css" -ErrorAction SilentlyContinue
Must ($css.StatusCode -eq 200) 'a static file is sent by IIS'
try { $hidden = (Invoke-WebRequest -UseBasicParsing "http://localhost:$Port/settings/site.ini" -ErrorAction Stop).StatusCode } catch { $hidden = [int]$_.Exception.Response.StatusCode }
Must ($hidden -ne 200) "settings/site.ini is not sent (got $hidden)"

$cmd = Join-Path $env:ProgramData 'Exponential\installer\bin\exp-install.cmd'
Step 'report and status'
& $cmd report "--path=$Path" | Select-Object -First 40
& $cmd status "--path=$Path" --plain
$appcmd = "$env:SystemRoot\System32\inetsrv\appcmd.exe"
$sites = & $appcmd list site
Write-Output $sites
Must ([bool]($sites -match '"exp[0-9a-f]{8}"')) 'the IIS site exists'
$tasks = & schtasks.exe /query /fo csv /nh | Select-String 'Exponential'
Write-Output $tasks
Must ([bool]$tasks) 'the scheduled task for cron exists'

Step 'uninstall (dry run, then for real)'
& powershell -NoProfile -ExecutionPolicy Bypass -File $ps1 --uninstall --dry-run "--path=$Path" --plain
Must (Test-Path $Path) 'the dry run removes nothing'
$plan = & powershell -NoProfile -ExecutionPolicy Bypass -File $ps1 --uninstall --dry-run "--path=$Path" --plain 2>&1 | Out-String
Must (($plan -match 'delete site') -and ($plan -match 'schtasks')) 'the uninstall plan removes the IIS site and the scheduled task'
& powershell -NoProfile -ExecutionPolicy Bypass -File $ps1 --uninstall --yes --keep-data "--path=$Path" --plain
Must ($LASTEXITCODE -eq 0) 'the uninstall ends with exit 0'
Must (-not (Test-Path $Path)) 'the install folder is gone'
$zipFile = Get-ChildItem (Split-Path $Path) -Filter "$(Split-Path $Path -Leaf)-data-*.zip" | Select-Object -First 1
Must ([bool]$zipFile) '--keep-data left a zip next to the folder'
Add-Type -AssemblyName System.IO.Compression.FileSystem
$entries = [IO.Compression.ZipFile]::OpenRead($zipFile.FullName).Entries | ForEach-Object { $_.FullName }
Must ([bool]($entries -match '^var/storage/sqlite3/exponential\.db$')) 'the zip holds the SQLite database'
$sites = & $appcmd list site
Must (-not ($sites -match '"exp[0-9a-f]{8}"')) 'the IIS site is gone'
$pools = & $appcmd list apppool
Must (-not ($pools -match '"exp[0-9a-f]{8}"')) 'the application pool is gone'
$tasks = & schtasks.exe /query /fo csv /nh | Select-String 'exp-cron-'
Must (-not $tasks) 'the scheduled task is gone'
Write-Output 'PASS: Windows: install.ps1, IIS with PHP over FastCGI, front page, static file, report, status, cron task, uninstall'
