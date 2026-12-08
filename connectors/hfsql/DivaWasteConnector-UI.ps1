<#
.SYNOPSIS
    The connector's window: everything it needs is entered here (ERP server and user, DivaWaste address and API key,
    the site and waste type of the offcuts, from when, how often), saved in config.json next to it, and every run shows
    what happens, line by line.

    Start it with Start-Connector.cmd (double-click). Secrets (HFSQL password, API key) are kept encrypted for the
    Windows user who saved them: the scheduled task runs as that same user.
#>
param([string]$Snapshot = '')
$ErrorActionPreference = 'Stop'
Add-Type -AssemblyName System.Windows.Forms, System.Drawing
[Windows.Forms.Application]::EnableVisualStyles()
[Net.ServicePointManager]::SecurityProtocol = [Net.SecurityProtocolType]::Tls12

$Folder = Split-Path -Parent $MyInvocation.MyCommand.Path
$ConfigPath = Join-Path $Folder 'config.json'
$Connector = Join-Path $Folder 'DivaWasteConnector.ps1'
$TaskName = 'DivaWaste ERP connector'
if (-not (Test-Path $ConfigPath)) { Copy-Item (Join-Path $Folder 'config.example.json') $ConfigPath }
$script:Config = Get-Content -Raw -Encoding UTF8 $ConfigPath | ConvertFrom-Json
$script:Run = $null
$script:SiteIds = @{}
# The store each ERP movement type puts stock into (TypeMvt.IdMgDestination), to propose the type of a store.
$script:MoveDestination = @{}
$script:Loading = $false
$script:Counted = ''

function Protect([string]$Plain) { return (ConvertTo-SecureString $Plain -AsPlainText -Force | ConvertFrom-SecureString) }
function Unprotect([string]$Protected) {
    $secure = ConvertTo-SecureString $Protected
    return [Runtime.InteropServices.Marshal]::PtrToStringAuto([Runtime.InteropServices.Marshal]::SecureStringToBSTR($secure))
}
function Set-Value($Object, [string]$Name, $Value) {
    if ($Object.PSObject.Properties[$Name]) { $Object.$Name = $Value } else { $Object | Add-Member -NotePropertyName $Name -NotePropertyValue $Value }
}
function Get-Value($Object, [string]$Name, $Default) {
    if ($null -ne $Object -and $Object.PSObject.Properties[$Name] -and $null -ne $Object.$Name) { return $Object.$Name }
    return $Default
}

# ---------------------------------------------------------------------------------------------------------------------
# The window

$form = New-Object Windows.Forms.Form
$form.Text = 'DivaWaste — connecteur ERP'
$form.Size = New-Object Drawing.Size(980, 900)
$form.MinimumSize = New-Object Drawing.Size(900, 700)
$form.StartPosition = 'CenterScreen'
$form.Font = New-Object Drawing.Font('Segoe UI', 9)

$layout = New-Object Windows.Forms.TableLayoutPanel
$layout.Dock = 'Fill'; $layout.Padding = '10,10,10,10'; $layout.ColumnCount = 2; $layout.RowCount = 4
[void]$layout.ColumnStyles.Add((New-Object Windows.Forms.ColumnStyle('Percent', 50)))
[void]$layout.ColumnStyles.Add((New-Object Windows.Forms.ColumnStyle('Percent', 50)))
[void]$layout.RowStyles.Add((New-Object Windows.Forms.RowStyle('Absolute', 250)))
[void]$layout.RowStyles.Add((New-Object Windows.Forms.RowStyle('Absolute', 240)))
[void]$layout.RowStyles.Add((New-Object Windows.Forms.RowStyle('Absolute', 46)))
[void]$layout.RowStyles.Add((New-Object Windows.Forms.RowStyle('Percent', 100)))
$form.Controls.Add($layout)

function New-Group([string]$Title, [int]$Column, [int]$Row) {
    $group = New-Object Windows.Forms.GroupBox
    $group.Text = $Title; $group.Dock = 'Fill'; $group.Padding = '8,6,8,6'
    $grid = New-Object Windows.Forms.TableLayoutPanel
    $grid.Dock = 'Fill'; $grid.ColumnCount = 2; $grid.AutoSize = $false
    [void]$grid.ColumnStyles.Add((New-Object Windows.Forms.ColumnStyle('Absolute', 120)))
    [void]$grid.ColumnStyles.Add((New-Object Windows.Forms.ColumnStyle('Percent', 100)))
    $group.Controls.Add($grid)
    $layout.Controls.Add($group, $Column, $Row)
    return $grid
}
function Add-Row($Grid, [string]$Label, $Control) {
    $text = New-Object Windows.Forms.Label
    $text.Text = $Label; $text.AutoSize = $true; $text.Anchor = 'Top, Left'; $text.Margin = '0,6,4,0'
    $Control.Dock = 'Fill'; $Control.Margin = '0,2,0,2'
    $row = $Grid.RowCount
    $Grid.RowCount = $row + 1
    [void]$Grid.RowStyles.Add((New-Object Windows.Forms.RowStyle('AutoSize')))
    $Grid.Controls.Add($text, 0, $row)
    $Grid.Controls.Add($Control, 1, $row)
    return $Control
}
function New-Text([string]$Value, [bool]$Secret = $false) {
    $box = New-Object Windows.Forms.TextBox
    $box.Text = $Value
    if ($Secret) { $box.UseSystemPasswordChar = $true }
    return $box
}
function New-Button([string]$Text, [scriptblock]$OnClick) {
    $button = New-Object Windows.Forms.Button
    $button.Text = $Text; $button.AutoSize = $true; $button.Height = 30; $button.Margin = '0,4,6,4'; $button.Padding = '6,0,6,0'
    $button.Add_Click($OnClick)
    return $button
}

# ERP
$erp = New-Group 'ERP (HFSQL)' 0 0
$h = $script:Config.hfsql
$erpServer = Add-Row $erp 'Serveur' (New-Text ([string](Get-Value $h 'server' '')))
$erpPort = Add-Row $erp 'Port' (New-Text ([string](Get-Value $h 'port' 4900)))
$erpDatabase = Add-Row $erp 'Base' (New-Text ([string](Get-Value $h 'database' '')))
$erpUser = Add-Row $erp 'Utilisateur' (New-Text ([string](Get-Value $h 'user' '')))
$erpPassword = Add-Row $erp 'Mot de passe' (New-Text '' $true)
$erpKept = [bool](Get-Value $h 'password_protected' '')
$erpStatus = New-Object Windows.Forms.Label
$erpStatus.AutoSize = $true; $erpStatus.ForeColor = 'DimGray'
$erpStatus.Text = $(if ($erpKept) { 'Mot de passe enregistré (tapez-en un autre pour le changer).' } else { '' })
$erpTest = New-Button 'Tester la connexion ERP' { Test-Erp }
$panel = New-Object Windows.Forms.FlowLayoutPanel; $panel.AutoSize = $true; $panel.Controls.Add($erpTest); $panel.Controls.Add($erpStatus)
[void](Add-Row $erp '' $panel)

# DivaWaste
$dw = New-Group 'DivaWaste' 1 0
$d = $script:Config.divawaste
$dwUrl = Add-Row $dw 'Adresse' (New-Text ([string](Get-Value $d 'url' 'https://greengenius.earth')))
$dwKey = Add-Row $dw 'Clé API' (New-Text '' $true)
$dwKept = [bool](Get-Value $d 'api_key_protected' '')
$dwHint = New-Object Windows.Forms.Label
$dwHint.AutoSize = $true; $dwHint.ForeColor = 'DimGray'; $dwHint.MaximumSize = New-Object Drawing.Size(420, 0)
$dwHint.Text = $(if ($dwKept) { 'Clé enregistrée (tapez-en une autre pour la changer).' } else { 'DivaWaste > Paramètres > Clés API, créée par l''administrateur de la société.' })
[void](Add-Row $dw '' $dwHint)
$dwStatus = New-Object Windows.Forms.Label
$dwStatus.AutoSize = $true; $dwStatus.ForeColor = 'DimGray'; $dwStatus.MaximumSize = New-Object Drawing.Size(420, 0)
$dwTest = New-Button 'Tester et charger les sites' { Test-DivaWaste }
$panel = New-Object Windows.Forms.FlowLayoutPanel; $panel.AutoSize = $true; $panel.Controls.Add($dwTest); $panel.Controls.Add($dwStatus)
[void](Add-Row $dw '' $panel)

# Offcuts
$waste = New-Group 'Chutes (lots de déchets)' 0 1
$w = $script:Config.waste
$wasteSite = Add-Row $waste 'Site' (New-Object Windows.Forms.ComboBox)
$wasteSite.Text = [string](Get-Value $w 'site' '')
$wasteZone = Add-Row $waste 'Zone' (New-Object Windows.Forms.ComboBox)
$wasteZone.Text = [string](Get-Value $w 'zone' '')
$wasteType = Add-Row $waste 'Type de déchet' (New-Object Windows.Forms.ComboBox)
$wasteType.Text = [string](Get-Value $w 'waste_type' '')
# Where the workshop puts its offcuts in the ERP, and the movement that puts them there: chosen from the ERP's own lists
# once it is connected (several: separated by commas).
$wasteStores = Add-Row $waste 'Magasin ERP' (New-Object Windows.Forms.ComboBox)
$wasteStores.Text = (@(Get-Value $w 'stores' @(18))) -join ', '
$wasteMoves = Add-Row $waste 'Mouvement ERP' (New-Object Windows.Forms.ComboBox)
$wasteMoves.Text = (@(Get-Value $w 'movement_types' @(23))) -join ', '
$wasteFound = New-Object Windows.Forms.Label
$wasteFound.AutoSize = $true; $wasteFound.ForeColor = 'DimGray'; $wasteFound.MaximumSize = New-Object Drawing.Size(420, 0)
$wasteFound.Text = 'Testez la connexion ERP pour choisir le magasin et le mouvement dans les listes de l''ERP.'
[void](Add-Row $waste '' $wasteFound)
$wasteSite.Add_SelectedIndexChanged({ Load-Zones })
$wasteStores.Add_SelectedIndexChanged({ if (-not $script:Loading) { Suggest-Moves; Count-Offcuts } })
$wasteMoves.Add_SelectedIndexChanged({ if (-not $script:Loading) { Count-Offcuts } })
$wasteStores.Add_Leave({ Count-Offcuts }); $wasteMoves.Add_Leave({ Count-Offcuts })

# What is sent
$what = New-Group 'Envoi' 1 1
$since = Add-Row $what 'Depuis le' (New-Object Windows.Forms.DateTimePicker)
$since.Format = 'Short'
try { $since.Value = [DateTime]::ParseExact([string](Get-Value $script:Config 'since' '2025-01-01'), 'yyyy-MM-dd', $null) } catch { }
$prices = Add-Row $what 'Prix' (New-Object Windows.Forms.CheckBox)
$prices.Text = 'Envoyer les prix des lots reçus'; $prices.Checked = [bool](Get-Value $script:Config 'send_prices' $true)
$allMaterials = Add-Row $what 'Matières' (New-Object Windows.Forms.CheckBox)
$allMaterials.Text = 'Toutes les matières des familles (sinon : celles utilisées)'; $allMaterials.Checked = ((Get-Value $script:Config 'materials_scope' 'used') -eq 'all')
$every = Add-Row $what 'Toutes les (min)' (New-Object Windows.Forms.NumericUpDown)
$every.Minimum = 5; $every.Maximum = 1440; $every.Value = [int](Get-Value $script:Config 'every_minutes' 30)
$since.Add_CloseUp({ Count-Offcuts })

# Buttons
$bar = New-Object Windows.Forms.FlowLayoutPanel
$bar.Dock = 'Fill'; $bar.WrapContents = $false
$layout.Controls.Add($bar, 0, 2); $layout.SetColumnSpan($bar, 2)
$btnSave = New-Button 'Enregistrer' { if (Save-Config) { Write-Line 'Configuration enregistrée.' 'ok' } }
$btnExport = New-Button 'Aperçu' { Start-Run @('-Export') 'Aperçu' }
$btnCheck = New-Button 'Vérifier' { Start-Run @('-DryRun') 'Vérification' }
$btnSend = New-Button 'Envoyer maintenant' { Start-Run @() 'Envoi' }
$btnSchedule = New-Button 'Planifier' { Set-Schedule }
$btnUnschedule = New-Button 'Arrêter' { Remove-Schedule }
$btnFolder = New-Button 'Dossier' { Start-Process explorer.exe $Folder }
foreach ($b in $btnSave, $btnExport, $btnCheck, $btnSend, $btnSchedule, $btnUnschedule, $btnFolder) { $bar.Controls.Add($b) }
$tips = New-Object Windows.Forms.ToolTip
$tips.SetToolTip($btnExport, 'Lit l''ERP et écrit dans le dossier export ce qui serait envoyé. Rien n''est envoyé.')
$tips.SetToolTip($btnCheck, 'Envoie à DivaWaste qui contrôle chaque ligne et n''écrit rien.')
$tips.SetToolTip($btnSend, 'Envoie ce qui a changé depuis le dernier envoi.')
$tips.SetToolTip($btnSchedule, 'Fait tourner l''envoi automatiquement, toutes les N minutes.')
$tips.SetToolTip($btnUnschedule, 'Arrête l''envoi automatique.')
$tips.SetToolTip($btnFolder, 'Ouvre le dossier du connecteur (journaux, aperçu, configuration).')
$btnSend.BackColor = [Drawing.Color]::FromArgb(17, 94, 89); $btnSend.ForeColor = 'White'

# Log
$logGroup = New-Object Windows.Forms.GroupBox
$logGroup.Text = 'Ce qui se passe'; $logGroup.Dock = 'Fill'
$layout.Controls.Add($logGroup, 0, 3); $layout.SetColumnSpan($logGroup, 2)
$log = New-Object Windows.Forms.RichTextBox
$log.Dock = 'Fill'; $log.ReadOnly = $true; $log.BackColor = [Drawing.Color]::FromArgb(20, 24, 28); $log.ForeColor = [Drawing.Color]::Gainsboro
$log.Font = New-Object Drawing.Font('Consolas', 9); $log.WordWrap = $false
$logGroup.Controls.Add($log)
$status = New-Object Windows.Forms.StatusStrip
$statusText = New-Object Windows.Forms.ToolStripStatusLabel
$statusText.Spring = $true; $statusText.TextAlign = 'MiddleLeft'
$progress = New-Object Windows.Forms.ToolStripProgressBar
$progress.Style = 'Marquee'; $progress.Visible = $false; $progress.Width = 160
[void]$status.Items.Add($statusText); [void]$status.Items.Add($progress)
$form.Controls.Add($status)

function Write-Line([string]$Text, [string]$Kind = '') {
    $color = [Drawing.Color]::Gainsboro
    if ($Kind -eq 'ok' -or $Text -match 'refused 0|nothing changed|Done in') { $color = [Drawing.Color]::FromArgb(110, 210, 150) }
    if ($Kind -eq 'warn' -or $Text -match ' WARN ') { $color = [Drawing.Color]::FromArgb(240, 190, 90) }
    if ($Kind -eq 'error' -or $Text -match ' ERROR |Exception|erreur') { $color = [Drawing.Color]::FromArgb(250, 110, 110) }
    $log.SelectionStart = $log.TextLength; $log.SelectionLength = 0
    $log.SelectionColor = $color
    $log.AppendText($Text + [Environment]::NewLine)
    $log.ScrollToCaret()
}

# ---------------------------------------------------------------------------------------------------------------------
# Settings

function Code([string]$Choice) {
    # "SFX - Usine de Sfax" -> "SFX"; a code typed by hand stays as it is.
    $i = $Choice.IndexOf(' - ')
    if ($i -gt 0) { return $Choice.Substring(0, $i).Trim() }
    return $Choice.Trim()
}

function Choice($Combo) {
    # The line chosen in the list, else what is typed.
    if ($Combo.SelectedIndex -ge 0) { return [string]$Combo.SelectedItem }
    return [string]$Combo.Text
}

function Ids([string]$Text) {
    # "18 - MAGASIN VALORISATION DES DECHETS" or "18, 19" -> 18, 19; a name is never read as a number.
    return @($Text -split '[,;]' | ForEach-Object { if ($_ -match '^\s*(\d+)') { [int]$Matches[1] } } | Select-Object -Unique)
}

function Show-Ids($Combo, $Ids) {
    # Each id with its name when the ERP's list is loaded.
    $labels = foreach ($id in @($Ids)) {
        $item = @($Combo.Items | Where-Object { ([string]$_) -like "$id - *" })[0]
        if ($item) { [string]$item } else { [string]$id }
    }
    $Combo.SelectedIndex = -1
    $Combo.Text = @($labels) -join ', '
}

function Save-Config {
    $port = 0
    if (-not [int]::TryParse($erpPort.Text, [ref]$port)) { Write-Line 'Le port HFSQL doit être un nombre.' 'error'; return $false }
    $c = $script:Config
    Set-Value $c.hfsql 'server' $erpServer.Text.Trim(); Set-Value $c.hfsql 'port' $port
    Set-Value $c.hfsql 'database' $erpDatabase.Text.Trim(); Set-Value $c.hfsql 'user' $erpUser.Text.Trim()
    if ($erpPassword.Text -ne '') { Set-Value $c.hfsql 'password_protected' (Protect $erpPassword.Text); Set-Value $c.hfsql 'password' ''; $erpPassword.Text = ''; $erpStatus.Text = 'Mot de passe enregistré.' }
    Set-Value $c.divawaste 'url' $dwUrl.Text.Trim().TrimEnd('/')
    if ($dwKey.Text -ne '') { Set-Value $c.divawaste 'api_key_protected' (Protect $dwKey.Text.Trim()); $dwKey.Text = ''; $dwHint.Text = 'Clé enregistrée (tapez-en une autre pour la changer).' }
    Set-Value $c.waste 'site' (Code $wasteSite.Text)
    $zone = Code $wasteZone.Text; if ($zone -eq '' -or $zone -like '(*') { $zone = $null }
    Set-Value $c.waste 'zone' $zone
    Set-Value $c.waste 'waste_type' (Code $wasteType.Text)
    Set-Value $c.waste 'stores' @(Ids (Choice $wasteStores))
    Set-Value $c.waste 'movement_types' @(Ids (Choice $wasteMoves))
    Set-Value $c 'since' $since.Value.ToString('yyyy-MM-dd')
    Set-Value $c 'send_prices' $prices.Checked
    Set-Value $c 'materials_scope' $(if ($allMaterials.Checked) { 'all' } else { 'used' })
    Set-Value $c 'every_minutes' ([int]$every.Value)
    $missing = @()
    if ($c.hfsql.server -eq '' -or $c.hfsql.database -eq '') { $missing += 'serveur et base HFSQL' }
    if (-not (Get-Value $c.divawaste 'api_key_protected' '')) { $missing += 'clé API' }
    if ($c.waste.site -eq '' -or $c.waste.waste_type -eq '') { $missing += 'site et type de déchet' }
    if (@($c.waste.stores).Count -eq 0 -or @($c.waste.movement_types).Count -eq 0) { $missing += 'magasin et mouvement ERP des coupons' }
    [IO.File]::WriteAllText($ConfigPath, ($c | ConvertTo-Json -Depth 5), (New-Object Text.UTF8Encoding $false))
    if ($missing.Count -gt 0) { Write-Line ('À compléter : ' + ($missing -join ', ') + '.') 'warn' }
    return $true
}

function Open-Erp {
    # A connection with what the window holds (read only: the connector only ever asks SELECT).
    $password = $erpPassword.Text
    if ($password -eq '' -and (Get-Value $script:Config.hfsql 'password_protected' '')) { $password = Unprotect $script:Config.hfsql.password_protected }
    $cs = "DRIVER={HFSQL};Server Name=$($erpServer.Text.Trim());Server Port=$($erpPort.Text.Trim());Database=$($erpDatabase.Text.Trim());UID=$($erpUser.Text.Trim());PWD=$password;"
    $connection = New-Object Data.Odbc.OdbcConnection $cs
    $connection.Open()
    return $connection
}

function Read-Erp($Connection, [string]$Sql) {
    if ($Sql -notmatch '^\s*SELECT\b') { throw 'Le connecteur ne fait que lire l''ERP.' }
    $command = $Connection.CreateCommand(); $command.CommandText = $Sql; $command.CommandTimeout = 120
    $table = New-Object Data.DataTable
    [void](New-Object Data.Odbc.OdbcDataAdapter $command).Fill($table)
    return ,$table
}

function Test-Erp {
    $connection = $null
    try {
        $form.Cursor = 'WaitCursor'
        $connection = Open-Erp
        $command = $connection.CreateCommand(); $command.CommandText = 'SELECT COUNT(*) FROM OFabrication'
        $count = $command.ExecuteScalar()
        $erpStatus.ForeColor = 'DarkGreen'; $erpStatus.Text = "Connecté : $count OF dans la base."
        Write-Line "ERP : connexion réussie à $($erpServer.Text)/$($erpDatabase.Text) ($count OF)." 'ok'
        Load-ErpLists $connection
    } catch {
        $erpStatus.ForeColor = 'Firebrick'; $erpStatus.Text = 'Échec : voir ci-dessous.'
        Write-Line ('ERP : ' + ($_.Exception.Message -replace "`r?`n", ' ')) 'error'
    } finally { if ($connection) { $connection.Close() }; $form.Cursor = 'Default' }
}

function Load-ErpLists($Connection) {
    # The ERP's stores and movement types, to choose where the offcuts arrive; what was chosen stays chosen.
    try {
        $script:Loading = $true
        $keepStores = Ids (Choice $wasteStores); $keepMoves = Ids (Choice $wasteMoves)
        $wasteStores.Items.Clear()
        foreach ($r in (Read-Erp $Connection 'SELECT IDMagasin, Magasin FROM Magasin ORDER BY IDMagasin').Rows) { [void]$wasteStores.Items.Add("$($r.IDMagasin) - $(([string]$r.Magasin).Trim())") }
        $wasteMoves.Items.Clear(); $script:MoveDestination = @{}
        foreach ($r in (Read-Erp $Connection 'SELECT IDTypeMvt, Libelle, IdMgDestination FROM TypeMvt ORDER BY IDTypeMvt').Rows) {
            [void]$wasteMoves.Items.Add("$($r.IDTypeMvt) - $(([string]$r.Libelle).Trim())")
            $script:MoveDestination[[int]$r.IDTypeMvt] = $(if ($r.IdMgDestination -is [DBNull]) { 0 } else { [int]$r.IdMgDestination })
        }
        Show-Ids $wasteStores $keepStores; Show-Ids $wasteMoves $keepMoves
        Write-Line "ERP : $($wasteStores.Items.Count) magasins et $($wasteMoves.Items.Count) types de mouvement chargés ; choisissez où arrivent les coupons, puis Enregistrer."
    } catch {
        Write-Line ('ERP : magasins et mouvements non lus (' + ($_.Exception.Message -replace "`r?`n", ' ') + ') ; tapez leurs numéros.') 'warn'
    } finally { $script:Loading = $false }
    $script:Counted = ''
    Count-Offcuts $Connection
}

function Suggest-Moves {
    # A store chosen, and no movement chosen that puts stock into it: the ERP's movements into that store are proposed.
    $stores = @(Ids (Choice $wasteStores))
    if ($stores.Count -eq 0 -or $script:MoveDestination.Count -eq 0) { return }
    $current = @(Ids (Choice $wasteMoves))
    if (@($current | Where-Object { $stores -contains $script:MoveDestination[$_] }).Count -gt 0) { return }
    $into = @($script:MoveDestination.Keys | Where-Object { $stores -contains $script:MoveDestination[$_] } | Sort-Object)
    if ($into.Count -eq 0) { return }
    $script:Loading = $true
    try { Show-Ids $wasteMoves $into } finally { $script:Loading = $false }
    Write-Line "Mouvement(s) de l'ERP qui entrent dans ce magasin proposé(s) : $($wasteMoves.Text)."
}

function Count-Offcuts($Connection = $null) {
    # How many offcuts the choice finds since the date: as many waste lots in DivaWaste.
    if ($script:Loading) { return }
    $stores = @(Ids (Choice $wasteStores)); $moves = @(Ids (Choice $wasteMoves))
    if ($stores.Count -eq 0 -or $moves.Count -eq 0) {
        $wasteFound.ForeColor = 'Firebrick'; $wasteFound.Text = 'Choisissez le magasin des déchets et le mouvement qui y met les coupons.'; $script:Counted = ''
        return
    }
    $key = ($stores -join ',') + '|' + ($moves -join ',') + '|' + $since.Value.ToString('yyyyMMdd')
    if ($key -eq $script:Counted) { return }
    $own = $null -eq $Connection
    try {
        $form.Cursor = 'WaitCursor'
        if ($own) { $Connection = Open-Erp }
        $command = $Connection.CreateCommand(); $command.CommandTimeout = 120
        $command.CommandText = "SELECT COUNT(*) FROM MvtStock WHERE TYPE IN ($($moves -join ', ')) AND IDMagasin IN ($($stores -join ', ')) AND DATE >= '$($since.Value.ToString('yyyyMMdd'))'"
        $n = [int]$command.ExecuteScalar()
        $script:Counted = $key
        $wasteFound.ForeColor = $(if ($n -gt 0) { 'DarkGreen' } else { 'DarkOrange' })
        $wasteFound.Text = $(if ($n -gt 0) { "$n coupon(s) dans l'ERP depuis le $($since.Value.ToString('dd/MM/yyyy')) : autant de lots de déchets." }
            else { "Aucun mouvement de ce type dans ce magasin depuis le $($since.Value.ToString('dd/MM/yyyy')) : vérifiez le choix." })
    } catch {
        $wasteFound.ForeColor = 'DimGray'; $wasteFound.Text = 'Comptage impossible sans connexion à l''ERP (testez-la).'
    } finally { if ($own -and $Connection) { $Connection.Close() }; $form.Cursor = 'Default' }
}

function Invoke-DivaWaste([string]$Path) {
    $key = $dwKey.Text.Trim()
    if ($key -eq '' -and (Get-Value $script:Config.divawaste 'api_key_protected' '')) { $key = Unprotect $script:Config.divawaste.api_key_protected }
    if ($key -eq '') { throw 'Saisissez la clé API.' }
    return Invoke-RestMethod -Uri ($dwUrl.Text.Trim().TrimEnd('/') + '/api/v1/' + $Path) -Headers @{ Authorization = "Bearer $key"; Accept = 'application/json' } -TimeoutSec 30
}

function Name($Value) {
    if ($Value -is [string]) { return $Value }
    if ($null -ne $Value -and $Value.PSObject.Properties['fr']) { return [string]$Value.fr }
    return [string]$Value
}

function Test-DivaWaste {
    try {
        $form.Cursor = 'WaitCursor'
        $me = (Invoke-DivaWaste 'me').data
        $access = (Invoke-DivaWaste 'me/access').data
        $dwStatus.ForeColor = 'DarkGreen'
        $dwStatus.Text = "Connecté : $($me.first_name) $($me.last_name), $($access.company.legal_name)."
        Write-Line "DivaWaste : la clé agit pour $($me.first_name) $($me.last_name) ($($me.email)), société $($access.company.legal_name)." 'ok'
        $keep = $wasteSite.Text
        $wasteSite.Items.Clear(); $script:SiteIds = @{}
        foreach ($s in @((Invoke-DivaWaste 'sites?per_page=100').data)) {
            if ($s.is_active -eq $false) { continue }
            $label = "$($s.code) - $($s.name)"; [void]$wasteSite.Items.Add($label); $script:SiteIds[$s.code] = $s.ulid
        }
        $wasteSite.Text = $keep
        $keepType = $wasteType.Text
        $wasteType.Items.Clear()
        foreach ($t in @((Invoke-DivaWaste 'waste-types?per_page=100').data)) {
            if ($t.is_active -eq $false -or $t.is_hazardous -eq $true) { continue }
            [void]$wasteType.Items.Add("$($t.code) - $(Name $t.name)")
        }
        $wasteType.Text = $keepType
        Write-Line "DivaWaste : $($wasteSite.Items.Count) site(s) et $($wasteType.Items.Count) type(s) de déchet chargés ; choisissez-les puis Enregistrer."
        Load-Zones
    } catch {
        $dwStatus.ForeColor = 'Firebrick'; $dwStatus.Text = 'Échec : voir ci-dessous.'
        Write-Line ('DivaWaste : ' + ($_.Exception.Message -replace "`r?`n", ' ')) 'error'
    } finally { $form.Cursor = 'Default' }
}

function Load-Zones {
    $code = Code $wasteSite.Text
    if (-not $script:SiteIds.ContainsKey($code)) { return }
    try {
        $keep = $wasteZone.Text
        $wasteZone.Items.Clear()
        [void]$wasteZone.Items.Add('(zone de stockage du site)')
        foreach ($z in @((Invoke-DivaWaste ('sites/' + $script:SiteIds[$code])).data.zones)) { if ($z.is_active -ne $false) { [void]$wasteZone.Items.Add("$($z.code) - $($z.name)") } }
        $wasteZone.Text = $(if ($keep) { $keep } else { '(zone de stockage du site)' })
    } catch { Write-Line ('Zones : ' + $_.Exception.Message) 'warn' }
}

# ---------------------------------------------------------------------------------------------------------------------
# Runs: the connector in its own process, its output shown as it comes

$timer = New-Object Windows.Forms.Timer
$timer.Interval = 400
$timer.Add_Tick({
    $r = $script:Run
    if ($null -eq $r) { return }
    foreach ($file in @($r.out, $r.err)) {
        if (-not (Test-Path $file)) { continue }
        $stream = New-Object IO.FileStream($file, [IO.FileMode]::Open, [IO.FileAccess]::Read, [IO.FileShare]::ReadWrite)
        try {
            $offset = $r.offsets[$file]
            if ($stream.Length -gt $offset) {
                $stream.Position = $offset
                $reader = New-Object IO.StreamReader($stream, [Text.Encoding]::UTF8)
                $text = $reader.ReadToEnd()
                $r.offsets[$file] = $stream.Length
                foreach ($line in ($text -split "`r?`n")) { if ($line.Trim() -ne '') { Write-Line $line $(if ($file -eq $r.err) { 'error' } else { '' }) } }
            }
        } finally { $stream.Dispose() }
    }
    if ($r.process.HasExited -and -not $r.done) {
        $r.done = $true
        $timer.Stop()
        $progress.Visible = $false
        Set-Busy $false
        if ($r.process.ExitCode -eq 0) { $statusText.Text = "$($r.label) terminé à $(Get-Date -Format 'HH:mm:ss')."; Write-Line "--- $($r.label) terminé." 'ok' }
        else { $statusText.Text = "$($r.label) en erreur (code $($r.process.ExitCode)) : voir le journal."; Write-Line "--- $($r.label) en erreur." 'error' }
        Remove-Item $r.out, $r.err -ErrorAction SilentlyContinue
        $script:Run = $null
        Show-Schedule
    }
})

function Set-Busy([bool]$Busy) {
    foreach ($b in $btnSave, $btnExport, $btnCheck, $btnSend, $btnSchedule, $btnUnschedule, $erpTest, $dwTest) { $b.Enabled = -not $Busy }
}

function Start-Run([string[]]$Arguments, [string]$Label) {
    if ($null -ne $script:Run) { return }
    if (-not (Save-Config)) { return }
    $out = Join-Path $env:TEMP ('divawaste-ui-' + [guid]::NewGuid().ToString('N') + '.out')
    $err = $out -replace '\.out$', '.err'
    $argumentLine = "-NoProfile -ExecutionPolicy Bypass -File `"$Connector`" -Config `"$ConfigPath`" " + ($Arguments -join ' ')
    $process = Start-Process powershell.exe -ArgumentList $argumentLine -WindowStyle Hidden -PassThru -RedirectStandardOutput $out -RedirectStandardError $err
    # Windows PowerShell gives the exit code only of a process whose handle was taken while it ran.
    $null = $process.Handle
    $script:Run = @{ process = $process; out = $out; err = $err; offsets = @{ $out = 0; $err = 0 }; label = $Label; done = $false }
    Write-Line ''
    Write-Line "--- $Label lancé à $(Get-Date -Format 'HH:mm:ss') (la première lecture de l'ERP prend environ une minute)."
    $statusText.Text = "$Label en cours..."
    $progress.Visible = $true
    Set-Busy $true
    $timer.Start()
}

# ---------------------------------------------------------------------------------------------------------------------
# Schedule: Windows runs the connector every N minutes as this user, even when nobody is signed in

function Show-Schedule {
    $task = Get-ScheduledTask -TaskName $TaskName -ErrorAction SilentlyContinue
    if ($null -eq $task) { $btnSchedule.Text = 'Planifier'; $statusText.Text = ($statusText.Text -replace ' \| .*$', '') + ' | Non planifié.'; return }
    $info = Get-ScheduledTaskInfo -TaskName $TaskName
    $btnSchedule.Text = 'Replanifier'
    $last = $(if ($info.LastRunTime -and $info.LastRunTime.Year -gt 2000) { $info.LastRunTime.ToString('dd/MM HH:mm') + ' (code ' + $info.LastTaskResult + ')' } else { 'jamais' })
    $statusText.Text = ($statusText.Text -replace ' \| .*$', '') + " | Planifié : dernier passage $last, prochain $($info.NextRunTime.ToString('dd/MM HH:mm'))."
}

function Set-Schedule {
    if (-not (Save-Config)) { return }
    $credential = Get-Credential -UserName "$env:USERDOMAIN\$env:USERNAME" -Message 'Mot de passe Windows de cet utilisateur, pour que la tâche tourne même sans session ouverte'
    if ($null -eq $credential) { return }
    try {
        $action = New-ScheduledTaskAction -Execute 'powershell.exe' -WorkingDirectory $Folder -Argument "-NoProfile -ExecutionPolicy Bypass -File `"$Connector`" -Config `"$ConfigPath`""
        $trigger = New-ScheduledTaskTrigger -Once -At (Get-Date).AddMinutes(2) -RepetitionInterval (New-TimeSpan -Minutes ([int]$every.Value))
        $settings = New-ScheduledTaskSettingsSet -MultipleInstances IgnoreNew -ExecutionTimeLimit (New-TimeSpan -Hours 2) -StartWhenAvailable
        Register-ScheduledTask -TaskName $TaskName -Action $action -Trigger $trigger -Settings $settings -User $credential.UserName `
            -Password $credential.GetNetworkCredential().Password -RunLevel Limited -Force | Out-Null
        Write-Line "Planifié toutes les $([int]$every.Value) minutes, sous $($credential.UserName). Premier passage dans 2 minutes." 'ok'
    } catch { Write-Line ('Planification : ' + $_.Exception.Message) 'error' }
    Show-Schedule
}

function Remove-Schedule {
    try { Unregister-ScheduledTask -TaskName $TaskName -Confirm:$false -ErrorAction Stop; Write-Line 'Planification arrêtée.' 'ok' }
    catch { Write-Line 'Aucune planification à arrêter.' 'warn' }
    Show-Schedule
}

# The last run of the day (scheduled or not), so the window opens on what happened.
$form.Add_Shown({
    $today = Join-Path $Folder ('logs\connector-' + (Get-Date -Format 'yyyy-MM-dd') + '.log')
    if (Test-Path $today) {
        Write-Line "Journal d'aujourd'hui ($today), dernières lignes :"
        foreach ($line in (Get-Content $today -Tail 15 -Encoding UTF8)) { Write-Line $line }
    } else { Write-Line 'Remplissez les réglages, testez les deux connexions, puis Aperçu, Vérifier et Envoyer maintenant.' }
    $statusText.Text = 'Prêt.'
    Show-Schedule
    # -Snapshot <png>: tests the ERP, runs a preview, saves a picture of the window and closes (to check the window).
    if ($Snapshot -ne '') {
        Test-Erp
        if ((Get-Value $script:Config.divawaste 'api_key_protected' '')) { Test-DivaWaste }
        Start-Run @('-Export') 'Aperçu'
        $watch = New-Object Windows.Forms.Timer
        $watch.Interval = 1000
        $watch.Add_Tick({
            if ($null -ne $script:Run) { return }
            $this.Stop()
            $bitmap = New-Object Drawing.Bitmap($form.Width, $form.Height)
            $form.DrawToBitmap($bitmap, (New-Object Drawing.Rectangle(0, 0, $form.Width, $form.Height)))
            $bitmap.Save($Snapshot, [Drawing.Imaging.ImageFormat]::Png)
            [IO.File]::WriteAllText(($Snapshot -replace '\.png$', '.txt'), $log.Text)
            $form.Close()
        })
        $watch.Start()
    }
})
$form.Add_FormClosing({ if ($null -ne $script:Run -and -not $script:Run.process.HasExited) { $_.Cancel = ([Windows.Forms.MessageBox]::Show('Un envoi est en cours. Fermer quand même ? (il continue en arrière-plan)', 'DivaWaste', 'YesNo') -eq 'No') } })
[void]$form.ShowDialog()
