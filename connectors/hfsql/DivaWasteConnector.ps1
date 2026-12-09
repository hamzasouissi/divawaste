<#
.SYNOPSIS
    Sends the data of a DIVA ERP (HFSQL database) to DivaWaste: suppliers, clients, raw materials, articles with their
    bill of materials, OFs, received lots with their price, consumptions of the OFs, and the offcuts put in the waste store.

.DESCRIPTION
    Runs on a Windows machine of the client's network that reaches the HFSQL server (ODBC driver "HFSQL" installed).
    It only reads the ERP (SELECT) and only calls out: DivaWaste's import API, with an API key, over HTTPS.

    Each run reads the ERP, keeps only the lines that changed since the last run (a fingerprint per line, kept in the
    state folder) and sends them, in the order DivaWaste needs them (materials before the articles that use them...).
    A line DivaWaste refuses is sent again next time; the reason is in the log.

      .\DivaWasteConnector.ps1 -SetKey              keep the API key (encrypted for this Windows user)
      .\DivaWasteConnector.ps1 -Export              write what would be sent to .\export, send nothing
      .\DivaWasteConnector.ps1 -DryRun              DivaWaste checks everything and writes nothing
      .\DivaWasteConnector.ps1                      send
      .\DivaWasteConnector.ps1 -Only materials,articles -Full    those targets only, every line again

.NOTES
    Windows PowerShell 5.1 or later. See README.md.
#>
[CmdletBinding()]
param(
    [string]$Config = '',
    [switch]$SetKey,
    [switch]$Export,
    [switch]$DryRun,
    [switch]$Full,
    [string[]]$Only
)

$ErrorActionPreference = 'Stop'
# The window reads what is printed as UTF-8 (accents of DivaWaste's messages); no console to set is no matter.
try { [Console]::OutputEncoding = New-Object Text.UTF8Encoding $false } catch { }
if ($Config -eq '') { $Config = Join-Path (Split-Path -Parent $MyInvocation.MyCommand.Path) 'config.json' }
Set-StrictMode -Version 1.0
$Invariant = [Globalization.CultureInfo]::InvariantCulture
$Targets = @('exchange_rates', 'suppliers', 'clients', 'materials', 'articles', 'orders', 'manufacturing_orders', 'of_sizes', 'spreads', 'produced_lots', 'received_lots', 'consumptions', 'expenses', 'waste_lots')
# DivaWaste's fields for each target, in the order of the file sent (docs: GET /api/v1/production/imports/targets).
$Fields = @{
    exchange_rates       = @('currency', 'rate', 'quote_currency', 'valid_from')
    suppliers            = @('code', 'name', 'email', 'phone')
    clients              = @('code', 'name', 'email', 'phone')
    materials            = @('reference', 'name', 'category', 'nature', 'unit', 'supplier', 'waste_type', 'width_cm', 'grammage_gsm', 'grammage_estimated',
                             'supplied_by_client', 'reference_price', 'reference_price_currency', 'reference_price_on', 'reference_price_source')
    articles             = @('reference', 'name', 'family', 'client', 'material', 'quantity_per_piece')
    orders               = @('order_number', 'client', 'article', 'quantity', 'unit_price', 'ordered_on', 'currency', 'status')
    manufacturing_orders = @('order_number', 'article', 'quantity_planned', 'client', 'started_on', 'finished_on', 'status', 'customer_order')
    of_sizes             = @('manufacturing_order', 'size', 'quantity')
    spreads              = @('manufacturing_order', 'material', 'length_m', 'layers_planned', 'layers_done', 'width_cm', 'cut_on', 'notes', 'external_reference')
    produced_lots        = @('lot_number', 'manufacturing_order', 'quantity', 'produced_on', 'status', 'delivered_on', 'external_reference')
    expenses             = @('manufacturing_order', 'reference', 'description', 'amount', 'category', 'incurred_on', 'currency')
    received_lots        = @('material', 'batch_number', 'supplier', 'received_on', 'batch_quantity', 'unit_price', 'currency', 'external_reference')
    consumptions         = @('manufacturing_order', 'material', 'batch_number', 'consumed_quantity', 'consumed_on', 'delivered_quantity')
    waste_lots           = @('site', 'zone', 'waste_type', 'material', 'material_quantity', 'material_unit', 'weight_estimated', 'generated_at', 'manufacturing_order', 'notes', 'external_reference')
}
# What makes a line the same line from one run to the next.
$Keys = @{
    exchange_rates = @('currency', 'quote_currency', 'valid_from')
    suppliers = @('code'); clients = @('code'); materials = @('reference'); articles = @('reference', 'material')
    orders = @('order_number'); manufacturing_orders = @('order_number'); received_lots = @('material', 'batch_number'); consumptions = @('manufacturing_order', 'material', 'batch_number'); waste_lots = @('external_reference')
    of_sizes = @('manufacturing_order', 'size'); spreads = @('external_reference'); produced_lots = @('lot_number'); expenses = @('manufacturing_order', 'reference')
}
# What the lines of a target are known by in the targets after it (a material by its reference, an OF by its number).
$Names = @{ suppliers = 'code'; clients = 'code'; materials = 'reference'; articles = 'reference'; orders = 'order_number'; manufacturing_orders = 'order_number' }
# Refusals written in the log, for each target; all of them go to logs\refused-<target>.csv.
$LoggedRefusals = 20

# ---------------------------------------------------------------------------------------------------------------------
# Configuration, log, state

$Settings = Get-Content -Raw -Encoding UTF8 $Config | ConvertFrom-Json
$Base = Split-Path -Parent (Resolve-Path $Config)
$StateDir = Join-Path $Base 'state'
$LogDir = Join-Path $Base 'logs'
$KeyFile = Join-Path $Base 'api-key.dat'
New-Item -ItemType Directory -Force $StateDir, $LogDir | Out-Null
$LogFile = Join-Path $LogDir ('connector-' + (Get-Date -Format 'yyyy-MM-dd') + '.log')

function Write-Log([string]$Message, [string]$Level = 'INFO') {
    $line = '{0} {1,-5} {2}' -f (Get-Date -Format 'yyyy-MM-dd HH:mm:ss'), $Level, $Message
    # Shared: a log open in an editor does not stop the run, and a log that cannot be written is not a failure.
    try {
        $stream = New-Object IO.FileStream($LogFile, [IO.FileMode]::Append, [IO.FileAccess]::Write, [IO.FileShare]::ReadWrite)
        $writer = New-Object IO.StreamWriter($stream, (New-Object Text.UTF8Encoding $false))
        $writer.WriteLine($line)
        $writer.Dispose()
    } catch { }
    if ($Level -eq 'ERROR') { Write-Host $line -ForegroundColor Red } elseif ($Level -eq 'WARN') { Write-Host $line -ForegroundColor Yellow } else { Write-Host $line }
}

function Read-State([string]$Name) {
    $path = Join-Path $StateDir "$Name.json"
    $map = @{}
    if (Test-Path $path) {
        $json = Get-Content -Raw -Encoding UTF8 $path | ConvertFrom-Json
        foreach ($p in $json.PSObject.Properties) { $map[$p.Name] = $p.Value }
    }
    return $map
}

function Save-State([string]$Name, [hashtable]$Map) {
    $path = Join-Path $StateDir "$Name.json"
    [IO.File]::WriteAllText($path, ($Map | ConvertTo-Json -Depth 3 -Compress), (New-Object Text.UTF8Encoding $false))
}

if ($SetKey) {
    $secure = Read-Host 'DivaWaste API key (Settings > API keys)' -AsSecureString
    # DPAPI: only this Windows user, on this machine, can read it back. The scheduled task must run as this user.
    ConvertFrom-SecureString $secure | Set-Content -Path $KeyFile -Encoding ASCII
    Write-Host "Key kept in $KeyFile (readable by $env:USERNAME on $env:COMPUTERNAME only)."
    return
}

# A secret kept encrypted (DPAPI) by the window or by -SetKey: only the Windows user who kept it can read it back.
function Unprotect([string]$Protected) {
    $secure = ConvertTo-SecureString $Protected
    return [Runtime.InteropServices.Marshal]::PtrToStringAuto([Runtime.InteropServices.Marshal]::SecureStringToBSTR($secure))
}

function Get-ApiKey {
    if ($env:DIVAWASTE_API_KEY) { return $env:DIVAWASTE_API_KEY }
    if ($Settings.divawaste.api_key_protected) { return (Unprotect ([string]$Settings.divawaste.api_key_protected)) }
    if (-not (Test-Path $KeyFile)) { throw "No API key: enter it in the connector window (or run .\DivaWasteConnector.ps1 -SetKey)." }
    return (Unprotect ((Get-Content $KeyFile) -join ''))
}

# ---------------------------------------------------------------------------------------------------------------------
# The ERP, read only

$h = $Settings.hfsql
$HfsqlPassword = [string]$h.password
if ($h.password_protected) { $HfsqlPassword = Unprotect ([string]$h.password_protected) }
$Connection = New-Object Data.Odbc.OdbcConnection ("DRIVER={HFSQL};Server Name=$($h.server);Server Port=$($h.port);Database=$($h.database);UID=$($h.user);PWD=$HfsqlPassword;")

function Invoke-Query([string]$Sql) {
    if ($Sql -notmatch '^\s*SELECT\b') { throw 'The connector only reads the ERP.' }
    $command = $Connection.CreateCommand()
    $command.CommandText = $Sql
    $command.CommandTimeout = 600
    $table = New-Object Data.DataTable
    [void](New-Object Data.Odbc.OdbcDataAdapter $command).Fill($table)
    return , $table
}

function Text($Value) {
    if ($null -eq $Value -or $Value -is [DBNull]) { return '' }
    if ($Value -is [DateTime]) { return $Value.ToString('yyyy-MM-dd', $Invariant) }
    if ($Value -is [double] -or $Value -is [single] -or $Value -is [decimal]) { return ([math]::Round([double]$Value, 4)).ToString($Invariant) }
    return ([string]$Value).Trim()
}

function Day($Value, [switch]$Planned) {
    if ($null -eq $Value -or $Value -is [DBNull] -or $Value -isnot [DateTime] -or $Value.Year -lt 1990) { return '' }
    # A date to come is not one DivaWaste takes for a lot or a consumption (an OF may plan one).
    if (-not $Planned -and $Value -gt (Get-Date)) { return (Get-Date).ToString('yyyy-MM-dd', $Invariant) }
    return $Value.ToString('yyyy-MM-dd', $Invariant)
}

$Since = [DateTime]::ParseExact([string]$Settings.since, 'yyyy-MM-dd', $Invariant)
$SinceSql = "'" + $Since.ToString('yyyyMMdd') + "'"
$Families = (@($Settings.material_families) | ForEach-Object { [int]$_ }) -join ', '

# The ERP's units, as DivaWaste names them; a material without a unit is counted in metres when it is a fabric.
$UnitWords = @{ 'PCS' = 'piece'; 'PC' = 'piece'; 'P' = 'piece'; 'PIS' = 'piece'; 'C' = 'piece'; 'U' = 'piece'; 'M' = 'm'; 'MTRS' = 'm'; 'ML' = 'm'; 'KG' = 'kg'; 'L' = 'l' }
function Unit([string]$Word, [int]$Family) {
    $key = $Word.Trim().ToUpperInvariant()
    if ($UnitWords.ContainsKey($key)) { return $UnitWords[$key] }
    if ($Family -eq [int]$Settings.fabric_family) { return 'm' }
    return 'piece'
}

# A reference given once stays: the first of several ERP lines that share a code keeps it, the others get "-<ERP id>".
$References = Read-State 'references'
$Taken = @{}
foreach ($kind in @($References.Keys)) {
    $map = @{}
    foreach ($p in $References[$kind].PSObject.Properties) { $map[$p.Name] = [string]$p.Value; $Taken["$kind|$($p.Value)"] = $true }
    $References[$kind] = $map
}
function Reference([string]$Kind, $Id, [string]$Code, [string]$Prefix) {
    if (-not $References.ContainsKey($Kind)) { $References[$Kind] = @{} }
    $id = [string]$Id
    if ($References[$Kind].ContainsKey($id)) { return $References[$Kind][$id] }
    $ref = $Code.Trim()
    if ($ref -eq '') { $ref = "$Prefix$id" }
    if ($Taken.ContainsKey("$Kind|$ref")) { $ref = "$ref-$id" }
    $References[$Kind][$id] = $ref
    $Taken["$Kind|$ref"] = $true
    return $ref
}

# ---------------------------------------------------------------------------------------------------------------------
# What is read

function Read-Erp {
    $rows = @{}
    foreach ($t in $Targets) { $rows[$t] = New-Object Collections.ArrayList }
    $mp = @{}        # IDMP -> material row of the ERP
    $needed = @{}    # IDMP the other targets use
    $ofs = @{}       # IDOFabrication -> OF number sent

    foreach ($r in (Invoke-Query 'SELECT IDFournisseur, Code, Fournisseur, Email, Tel FROM Fournisseur').Rows) {
        if ((Text $r.Fournisseur) -eq '') { continue }
        [void]$rows.suppliers.Add([ordered]@{ code = (Text $r.Code); name = (Text $r.Fournisseur); email = (Text $r.Email); phone = (Text $r.Tel) })
    }
    foreach ($r in (Invoke-Query 'SELECT IDClient, Code, Client, Email, Tel FROM Client').Rows) {
        if ((Text $r.Client) -eq '') { continue }
        $code = Text $r.Code; if ($code -eq '') { $code = 'CL' + $r.IDClient }
        [void]$rows.clients.Add([ordered]@{ code = $code; name = (Text $r.Client); email = (Text $r.Email); phone = (Text $r.Tel) })
    }
    $clientCodes = @{}
    foreach ($r in (Invoke-Query 'SELECT IDClient, Code FROM Client').Rows) { $code = Text $r.Code; if ($code -eq '') { $code = 'CL' + $r.IDClient }; $clientCodes[[string]$r.IDClient] = $code }

    foreach ($r in (Invoke-Query "SELECT p.IDMP, p.CodeMP, p.Description, p.Composition, p.Unite, p.IDMPFamille, p.IDMPSFamille, p.Dimensions, p.Valeur, f.Famille, s.Code AS supplier FROM MP p LEFT JOIN MP_Famille f ON f.IDMPFamille = p.IDMPFamille LEFT JOIN Fournisseur s ON s.IDFournisseur = p.IDFournisseurDFT WHERE p.IDMPFamille IN ($Families) ORDER BY p.IDMP").Rows) {
        $mp[[string]$r.IDMP] = $r
    }
    $materialRef = { param($id) if ($mp.ContainsKey([string]$id)) { $needed[[string]$id] = $true; return (Reference 'materials' $id (Text $mp[[string]$id].CodeMP) 'MP-') } return $null }

    # OFs started (or created) since the date chosen, and the articles they make.
    $ofRows = Invoke-Query "SELECT o.IDOFabrication, o.OFAbrication, o.IDArticle, o.Quantite, o.IDClient, o.DtDebut, o.DtFin, o.IDStepOF, o.CloturerLe FROM OFabrication o WHERE o.DtDebut >= $SinceSql OR o.DateCreation >= $SinceSql OR o.SaisiLe >= $SinceSql ORDER BY o.IDOFabrication"
    $articleIds = @{}
    foreach ($r in $ofRows.Rows) { $articleIds[[string]$r.IDArticle] = $true }
    $articleRef = @{}
    if ($articleIds.Count -gt 0) {
        $articles = Invoke-Query ("SELECT a.IDArticle, a.Code, a.Article, a.IDClient, f.Famille FROM Article a LEFT JOIN ArFamille f ON f.IDArFamille = a.IDArFamille WHERE a.IDArticle IN (" + (($articleIds.Keys | Sort-Object { [int]$_ }) -join ', ') + ') ORDER BY a.IDArticle')
        $bom = @{}   # IDArticle -> (IDMP -> quantity per piece)
        foreach ($n in (Invoke-Query ("SELECT IDArticle, IDMP, Qtte FROM Nomenclature WHERE Qtte > 0 AND IDArticle IN (" + (($articleIds.Keys | Sort-Object { [int]$_ }) -join ', ') + ')')).Rows) {
            $article = [string]$n.IDArticle; $material = [string]$n.IDMP
            if (-not $bom.ContainsKey($article)) { $bom[$article] = [ordered]@{} }
            # The same material twice on a bill of materials: one line, the quantities added.
            if ($bom[$article].Contains($material)) { $bom[$article][$material] += [double]$n.Qtte } else { $bom[$article][$material] = [double]$n.Qtte }
        }
        foreach ($a in $articles.Rows) {
            $ref = Reference 'articles' $a.IDArticle (Text $a.Code) 'ART-'
            $articleRef[[string]$a.IDArticle] = $ref
            $client = ''; if ($clientCodes.ContainsKey([string]$a.IDClient)) { $client = $clientCodes[[string]$a.IDClient] }
            $sent = 0
            if ($bom.ContainsKey([string]$a.IDArticle)) {
                $lines = $bom[[string]$a.IDArticle]
                foreach ($id in @($lines.Keys)) {
                    $material = & $materialRef $id
                    if ($null -eq $material) { continue }
                    [void]$rows.articles.Add([ordered]@{ reference = $ref; name = (Text $a.Article); family = (Text $a.Famille); client = $client; material = $material; quantity_per_piece = (Text $lines[$id]) })
                    $sent++
                }
            }
            if ($sent -eq 0) { [void]$rows.articles.Add([ordered]@{ reference = $ref; name = (Text $a.Article); family = (Text $a.Famille); client = $client; material = ''; quantity_per_piece = '' }) }
        }
    }
    # What each OF boxed (Colis) and in which shipment (Expedition): its finished goods, and what says it is finished.
    $ofIn = (@($ofRows.Rows | ForEach-Object { [int]$_.IDOFabrication }) | Sort-Object) -join ', '
    $boxed = @{}       # IDOFabrication -> @{ pieces; last shipped }
    $shipments = [ordered]@{}   # "IDOF|IDExpedition" -> one produced lot
    if ($ofIn -ne '') {
        foreach ($c in (Invoke-Query "SELECT c.IDOFabrication, c.IDExpedition, c.Qtte, c.SaisiLe, e.LibExpedition, e.DateCreation, e.DatEExpedition FROM Colis c LEFT JOIN Expedition e ON e.IDExpedition = c.IDExpedition WHERE c.Qtte > 0 AND c.IDOFabrication IN ($ofIn) ORDER BY c.IDColis").Rows) {
            $of = [string]$c.IDOFabrication; $exp = [int]$c.IDExpedition
            if (-not $boxed.ContainsKey($of)) { $boxed[$of] = @{ pieces = 0.0; last = [DateTime]::MinValue } }
            $boxed[$of].pieces += [double]$c.Qtte
            $key = "$of|$exp"
            if (-not $shipments.Contains($key)) {
                $on = $null; if ($c.DatEExpedition -is [DateTime] -and $c.DatEExpedition.Year -gt 1990) { $on = $c.DatEExpedition } elseif ($c.DateCreation -is [DateTime] -and $c.DateCreation.Year -gt 1990) { $on = $c.DateCreation }
                $shipments[$key] = @{ of = $of; exp = $exp; label = (Text $c.LibExpedition); pieces = 0.0; first = $c.SaisiLe; shipped = $on }
            }
            $shipments[$key].pieces += [double]$c.Qtte
            if ($c.SaisiLe -is [DateTime] -and ($shipments[$key].first -isnot [DateTime] -or $c.SaisiLe -lt $shipments[$key].first)) { $shipments[$key].first = $c.SaisiLe }
            if ($exp -gt 0 -and $shipments[$key].shipped -is [DateTime] -and $shipments[$key].shipped -gt $boxed[$of].last) { $boxed[$of].last = $shipments[$key].shipped }
        }
    }
    # The ERP's stages that still plan an OF, and those that end it; the others say it is under way.
    $steps = $Settings.of_steps
    $plannedSteps = @(1, 4); $completedSteps = @(5, 8)
    if ($null -ne $steps) { $plannedSteps = @($steps.planned | ForEach-Object { [int]$_ }); $completedSteps = @($steps.completed | ForEach-Object { [int]$_ }) }
    foreach ($r in $ofRows.Rows) {
        if (-not $articleRef.ContainsKey([string]$r.IDArticle)) { continue }
        $number = Reference 'manufacturing_orders' $r.IDOFabrication (Text $r.OFAbrication) 'OF-'
        $ofs[[string]$r.IDOFabrication] = $number
        $client = ''; if ($clientCodes.ContainsKey([string]$r.IDClient)) { $client = $clientCodes[[string]$r.IDClient] }
        $planned = [int][math]::Round([double]$r.Quantite); if ($planned -lt 1) { $planned = 1 }
        $start = Day $r.DtDebut -Planned; $end = Day $r.DtFin -Planned
        # An end before the start is a date not kept up in the ERP.
        if ($start -ne '' -and $end -ne '' -and $end -lt $start) { $end = '' }
        # Where it stands. The stage of the ERP is not always kept up: an OF closed, or whose pieces all left, is finished;
        # one that shipped some is under way; else its stage says.
        $box = $boxed[[string]$r.IDOFabrication]
        $pieces = 0.0; if ($null -ne $box) { $pieces = $box.pieces }
        $closed = $r.CloturerLe -is [DateTime] -and $r.CloturerLe.Year -gt 1990
        $step = 0; if ($r.IDStepOF -isnot [DBNull]) { $step = [int]$r.IDStepOF }
        if ($closed -or $pieces -ge $planned -or $completedSteps -contains $step) { $status = 'completed' }
        elseif ($pieces -gt 0 -or ($step -gt 0 -and $plannedSteps -notcontains $step)) { $status = 'in_progress' }
        else { $status = 'planned' }
        # A finished OF ends on its end date, else the day it was closed, else its last shipment.
        if ($status -eq 'completed' -and $end -eq '') {
            if ($closed) { $end = Day $r.CloturerLe } elseif ($null -ne $box -and $box.last -gt [DateTime]::MinValue) { $end = Day $box.last }
            if ($start -ne '' -and $end -ne '' -and $end -lt $start) { $end = $start }
        }
        [void]$rows.manufacturing_orders.Add([ordered]@{ order_number = $number; article = $articleRef[[string]$r.IDArticle]; quantity_planned = [string]$planned; client = $client
            started_on = $start; finished_on = $end; status = $status })
    }

    # The pieces of each size of an OF.
    if ($ofIn -ne '') {
        $sized = [ordered]@{}
        foreach ($s in (Invoke-Query "SELECT IDOFabrication, LibTaille, Quantite FROM DetOFTaille WHERE Quantite > 0 AND IDOFabrication IN ($ofIn) ORDER BY IDDetLctTaille").Rows) {
            if (-not $ofs.ContainsKey([string]$s.IDOFabrication)) { continue }
            $size = Text $s.LibTaille; if ($size -eq '') { continue }
            if ($size.Length -gt 20) { $size = $size.Substring(0, 20) }
            $key = "$($s.IDOFabrication)|$size"
            if ($sized.Contains($key)) { $sized[$key].qty += [double]$s.Quantite } else { $sized[$key] = @{ of = [string]$s.IDOFabrication; size = $size; qty = [double]$s.Quantite } }
        }
        foreach ($e in $sized.Values) { [void]$rows.of_sizes.Add([ordered]@{ manufacturing_order = $ofs[$e.of]; size = $e.size; quantity = [string][int][math]::Round($e.qty) }) }
    }

    # Finished goods: one produced lot per OF and shipment, delivered the day it left.
    foreach ($e in $shipments.Values) {
        if (-not $ofs.ContainsKey($e.of)) { continue }
        $number = $ofs[$e.of]
        $label = $e.label; if ($e.exp -le 0) { $label = 'STOCK' } elseif ($label -eq '') { $label = 'EXP-' + $e.exp }
        $lot = "$number / $label"; if ($lot.Length -gt 60) { $lot = $lot.Substring(0, 60) }
        $shippedOn = ''; if ($e.exp -gt 0 -and $e.shipped -is [DateTime]) { $shippedOn = Day $e.shipped }
        [void]$rows.produced_lots.Add([ordered]@{ lot_number = $lot; manufacturing_order = $number; quantity = [string][int][math]::Round($e.pieces)
            produced_on = (Day $e.first); status = $(if ($e.exp -gt 0) { 'delivered' } else { 'produced' }); delivered_on = $shippedOn
            external_reference = "HF-EXP-$($e.exp)-$($e.of)" })
    }

    # Consumption of an OF: what left for it (trims, rolls) less what came back, lot by lot when the ERP names it.
    if ($ofs.Count -gt 0) {
        $consumed = @{}
        # The received lots this run sends (below): a consumption names one of them, else it stays "lot non précisé".
        $lotNumbers = @{}
        foreach ($l in (Invoke-Query "SELECT DISTINCT m.IDMP, m.IDMP_Lot, l.NumLot FROM MvtStock m JOIN MP_Lot l ON l.IDMP_Lot = m.IDMP_Lot WHERE m.TYPE = 1 AND m.IDMP_Lot > 0 AND m.DATE >= $SinceSql").Rows) {
            $n = Text $l.NumLot; if ($n -eq '') { $n = 'LOT-' + $l.IDMP_Lot }
            $lotNumbers["$($l.IDMP)|$($l.IDMP_Lot)"] = $n
        }
        # The roll's lot when the move does not say it. QR is the quantity moved: Qtte is rounded, and on some exits of
        # trims and packaging it holds the stock left (6094 cartons « for » an OF of 400 pieces that took 20).
        $moves = Invoke-Query "SELECT m.IDOFabrication, m.IDMP, m.IDMP_Conteneur, m.TYPE, m.Qtte, m.QR, m.DATE, m.IDMP_Lot, c.IDMP_Lot AS roll_lot FROM MvtStock m LEFT JOIN MP_Conteneur c ON c.IDMP_Conteneur = m.IDMP_Conteneur WHERE m.TYPE IN (6, 7, 14, 15, 17, 20, 21) AND m.IDOFabrication > 0 AND m.DATE >= $SinceSql"
        $lotOf = { param($m) $id = 0; if ($m.IDMP_Lot -isnot [DBNull] -and [int]$m.IDMP_Lot -gt 0) { $id = [int]$m.IDMP_Lot } elseif ($m.roll_lot -isnot [DBNull] -and [int]$m.roll_lot -gt 0) { $id = [int]$m.roll_lot }
            if ($id -gt 0 -and $lotNumbers.ContainsKey("$($m.IDMP)|$id")) { return $lotNumbers["$($m.IDMP)|$id"] }; return '' }
        $qtyOf = { param($m) if (@(6, 7) -contains [int]$m.TYPE -and $m.QR -isnot [DBNull] -and [double]$m.QR -ne 0) { return [math]::Abs([double]$m.QR) }; return [double]$m.Qtte }
        # What the store delivered to the cutting room for the OF (20: the rolls sent there, the workshop's « métrage livré
        # magasin »), each roll once (the ERP writes the move out of the store and into the cutting room). Not consumption:
        # the roll counts by its cut (7), what it really gave; what was delivered and never cut nor became waste is missing.
        $delivered = @{}
        $sentToCutting = @{}
        # A roll sent to a subcontractor (21) that the cutting room never cut (no 7 for it) was cut there: it counts once, the ERP
        # writing each of these moves twice. One cut here is counted by its 7, the metres it really gave.
        $cutHere = @{}; foreach ($m in $moves.Rows) { if ([int]$m.TYPE -eq 7) { $cutHere[[string]$m.IDMP_Conteneur] = $true } }
        $sentOut = @{}
        foreach ($m in $moves.Rows) {
            if (-not $ofs.ContainsKey([string]$m.IDOFabrication)) { continue }
            if ([int]$m.TYPE -eq 20) {
                $move = "$($m.IDMP_Conteneur)|$($m.IDOFabrication)|$($m.Qtte)|$(Day $m.DATE)"
                if ([int]$m.IDMP_Conteneur -gt 0 -and $sentToCutting.ContainsKey($move)) { continue }
                $sentToCutting[$move] = $true
                $key = "$($m.IDOFabrication)|$($m.IDMP)|$(& $lotOf $m)"
                $delivered[$key] = [double]$delivered[$key] + [double]$m.Qtte
                continue
            }
            if ([int]$m.TYPE -eq 21) {
                if ([int]$m.IDMP_Conteneur -le 0 -or $cutHere.ContainsKey([string]$m.IDMP_Conteneur)) { continue }
                $move = "$($m.IDMP_Conteneur)|$($m.IDOFabrication)|$($m.Qtte)|$(Day $m.DATE)"
                if ($sentOut.ContainsKey($move)) { continue }
                $sentOut[$move] = $true
            }
            $key = "$($m.IDOFabrication)|$($m.IDMP)|$(& $lotOf $m)"
            $q = & $qtyOf $m; if (@(14, 15, 17) -contains [int]$m.TYPE) { $q = -$q }
            if (-not $consumed.ContainsKey($key)) { $consumed[$key] = @{ qty = 0.0; last = [DateTime]::MinValue } }
            $consumed[$key].qty += $q
            if ($m.DATE -is [DateTime] -and $m.DATE -gt $consumed[$key].last) { $consumed[$key].last = $m.DATE }
        }
        # A fabric delivered and not cut yet is a line too: nothing consumed, its metres delivered.
        foreach ($key in $delivered.Keys) { if (-not $consumed.ContainsKey($key)) { $consumed[$key] = @{ qty = 0.0; last = [DateTime]::MinValue } } }
        # A material whose consumption names its lots also gets its line without a lot, at 0 when nothing is left without
        # one: DivaWaste then drops the line "lot non précisé" an earlier run sent (it would count twice).
        $named = @{}
        foreach ($key in @($consumed.Keys)) { $parts = $key.Split('|'); if ($parts[2] -ne '') { $named["$($parts[0])|$($parts[1])|"] = $true } }
        foreach ($key in $named.Keys) { if (-not $consumed.ContainsKey($key)) { $consumed[$key] = @{ qty = 0.0; last = [DateTime]::MinValue } } }
        foreach ($key in $consumed.Keys) {
            $parts = $key.Split('|')
            $given = 0.0; if ($delivered.ContainsKey($key)) { $given = $delivered[$key] }
            if ($consumed[$key].qty -le 0 -and $given -le 0 -and -not ($parts[2] -eq '' -and $named.ContainsKey($key))) { continue }
            $material = & $materialRef $parts[1]
            if ($null -eq $material) { continue }
            [void]$rows.consumptions.Add([ordered]@{ manufacturing_order = $ofs[$parts[0]]; material = $material; batch_number = $parts[2]
                consumed_quantity = (Text ([math]::Max(0.0, $consumed[$key].qty))); consumed_on = (Day $consumed[$key].last); delivered_quantity = $(if ($given -gt 0) { Text $given } else { '' }) })
        }
    }

    # Received lots: what came in under each lot of the ERP, at the price of its purchase order line.
    $currencies = @{}
    foreach ($r in (Invoke-Query 'SELECT IDTauxChange, IDDevise FROM TauxChange').Rows) {
        $code = $Settings.currencies.([string]$r.IDDevise); if ($code) { $currencies[[string]$r.IDTauxChange] = $code }
    }

    # Exchange rates (money: only when prices are sent). The ERP keeps one rate per currency against the one whose rate is 1
    # (1 EUR = 3.358 DT): sent as such, from the day it was last changed; a new rate of the ERP is a new line, the old ones stay.
    if ($Settings.send_prices) {
        $rateRows = @((Invoke-Query 'SELECT IDTauxChange, IDDevise, TauxChange, SaisiLe, ModifieLe FROM TauxChange').Rows)
        $unit = @($rateRows | Where-Object { $_.TauxChange -isnot [DBNull] -and [double]$_.TauxChange -eq 1 })
        $quote = ''; if ($unit.Count -gt 0) { $quote = [string]$Settings.currencies.([string]$unit[0].IDDevise) }
        foreach ($r in $rateRows) {
            $code = [string]$Settings.currencies.([string]$r.IDDevise)
            if ($quote -eq '' -or $code -eq '' -or $code -eq $quote -or $r.TauxChange -is [DBNull] -or [double]$r.TauxChange -le 0) { continue }
            $on = $r.ModifieLe; if ($on -isnot [DateTime] -or $on.Year -lt 1990) { $on = $r.SaisiLe }
            [void]$rows.exchange_rates.Add([ordered]@{ currency = $code; rate = (Text $r.TauxChange); quote_currency = $quote; valid_from = (Day $on) })
        }
    }

    # What the company buys itself: a material with a purchase invoice, a purchase order or a supplier's price. The others
    # come from the client (work "à façon": its fabric and trims, received as imports) and cost the company nothing.
    $bought = @{}
    foreach ($sql in @('SELECT DISTINCT IDMP FROM LigneAchat WHERE Prix > 0', 'SELECT DISTINCT IDMP FROM LigneCmdAchat WHERE Prix > 0', 'SELECT DISTINCT IDMP FROM FournisseurMP WHERE DernierPrix > 0')) {
        foreach ($r in (Invoke-Query $sql).Rows) { $bought[[string]$r.IDMP] = $true }
    }
    $clientSupplied = { param($mpId) [string]$Settings.client_supplied -ne 'none' -and -not $bought.ContainsKey([string]$mpId) }

    # Selling prices. The ERP has no order per OF and invoices articles, not OFs: an OF with a price becomes a client order of
    # its own (CMD-<OF>), its client, its article, its pieces, at the price the article was invoiced at when the OF was made
    # (the last invoice up to its last shipment, else its end, else its start; none before: the first after), else at the
    # article's price (PrixFac, which the ERP keeps at the last invoiced one). The OF names that order: its gain is known.
    if ($Settings.send_prices -and $ofIn -ne '') {
        $artIn = (@($ofRows.Rows | ForEach-Object { [int]$_.IDArticle }) | Sort-Object -Unique) -join ', '
        $sold = @{}   # IDArticle -> invoiced prices, oldest first
        $rates = @{}
        foreach ($r in (Invoke-Query "SELECT l.IDArticle, l.PrixVente, l.Remise, f.DateFacture, f.IDTauxChange FROM LigneFac l JOIN Facture f ON f.IDFacture = l.IDFacture WHERE l.PrixVente > 0 AND l.IDArticle IN ($artIn) ORDER BY f.DateFacture").Rows) {
            $price = [double]$r.PrixVente
            if ($r.Remise -isnot [DBNull] -and [double]$r.Remise -gt 0) { $price = $price * (1 - [double]$r.Remise / 100) }
            if (-not $sold.ContainsKey([string]$r.IDArticle)) { $sold[[string]$r.IDArticle] = New-Object Collections.ArrayList }
            [void]$sold[[string]$r.IDArticle].Add(@{ on = $r.DateFacture; price = $price; rate = [string]$r.IDTauxChange })
            $rates[[string]$r.IDTauxChange] = [int]$rates[[string]$r.IDTauxChange] + 1
        }
        # A price of the article sheet is in the currency the company invoices in.
        $usual = [string]$Settings.default_currency
        $mostUsed = @($rates.GetEnumerator() | Sort-Object Value -Descending)
        if ($mostUsed.Count -gt 0 -and $currencies.ContainsKey([string]$mostUsed[0].Key)) { $usual = $currencies[[string]$mostUsed[0].Key] }
        $sheet = @{}
        foreach ($r in (Invoke-Query "SELECT IDArticle, PrixFac FROM Article WHERE PrixFac > 0 AND IDArticle IN ($artIn)").Rows) { $sheet[[string]$r.IDArticle] = [double]$r.PrixFac }
        $ofRow = @{}; foreach ($row in $rows.manufacturing_orders) { $ofRow[[string]$row.order_number] = $row }
        foreach ($r in $ofRows.Rows) {
            $id = [string]$r.IDOFabrication
            if (-not $ofs.ContainsKey($id)) { continue }
            $row = $ofRow[[string]$ofs[$id]]
            if ($null -eq $row -or [string]$row.client -eq '') { continue }
            $when = $null
            if ($boxed.ContainsKey($id) -and $boxed[$id].last -gt [DateTime]::MinValue) { $when = $boxed[$id].last }
            elseif ($r.DtFin -is [DateTime] -and $r.DtFin.Year -gt 1990) { $when = $r.DtFin }
            elseif ($r.DtDebut -is [DateTime] -and $r.DtDebut.Year -gt 1990) { $when = $r.DtDebut }
            $price = $null; $currency = $usual
            $invoiced = $sold[[string]$r.IDArticle]
            if ($null -ne $invoiced) {
                $pick = $invoiced[$invoiced.Count - 1]
                if ($null -ne $when) {
                    $pick = $invoiced[0]
                    foreach ($i in $invoiced) { if ($i.on -is [DateTime] -and $i.on -le $when) { $pick = $i } }
                }
                $price = $pick.price
                if ($currencies.ContainsKey($pick.rate)) { $currency = $currencies[$pick.rate] }
            } elseif ($sheet.ContainsKey([string]$r.IDArticle)) { $price = $sheet[[string]$r.IDArticle] }
            if ($null -eq $price) { continue }
            $order = 'CMD-' + $row.order_number
            [void]$rows.orders.Add([ordered]@{ order_number = $order; client = $row.client; article = $row.article; quantity = $row.quantity_planned
                unit_price = (Text ([math]::Round($price, 4))); ordered_on = $row.started_on; currency = $currency
                status = $(switch ([string]$row.status) { 'completed' { 'completed' } 'in_progress' { 'in_progress' } 'cancelled' { 'cancelled' } default { 'open' } }) })
            $row['customer_order'] = $order
        }
    }
    # A lot of the ERP is named after its purchase order: the order gives the supplier, and the price of its line.
    $orders = @{}
    foreach ($r in (Invoke-Query 'SELECT c.numCMdAchat, s.Code AS supplier FROM CmdAchat c LEFT JOIN Fournisseur s ON s.IDFournisseur = c.IDFournisseur').Rows) { $orders[(Text $r.numCMdAchat)] = (Text $r.supplier) }
    $orderPrices = @{}
    $orderLatest = @{}     # IDMP -> the price of its latest purchase order
    $invoicePrices = @{}   # IDMP -> invoiced prices, oldest first
    if ($Settings.send_prices) {
        foreach ($r in (Invoke-Query 'SELECT c.numCMdAchat, l.IDMP, l.Prix, c.IDTauxChange, c.DATE FROM LigneCmdAchat l JOIN CmdAchat c ON c.IDCmd_Achat = l.IDCmd_Achat WHERE l.Prix > 0').Rows) {
            $orderPrices["$(Text $r.numCMdAchat)|$($r.IDMP)"] = @{ price = [double]$r.Prix; rate = [string]$r.IDTauxChange }
            $last = $orderLatest[[string]$r.IDMP]
            if ($null -eq $last -or ($r.DATE -is [DateTime] -and ($last.on -isnot [DateTime] -or $r.DATE -ge $last.on))) { $orderLatest[[string]$r.IDMP] = @{ price = [double]$r.Prix; rate = [string]$r.IDTauxChange; on = $r.DATE } }
        }
        foreach ($r in (Invoke-Query 'SELECT l.IDMP, l.Prix, a.DATE, a.IDTauxChange FROM LigneAchat l JOIN Achat a ON a.IDAchat = l.IDAchat WHERE l.Prix > 0 AND l.IDMP > 0 ORDER BY a.DATE').Rows) {
            $id = [string]$r.IDMP
            if (-not $invoicePrices.ContainsKey($id)) { $invoicePrices[$id] = New-Object Collections.ArrayList }
            [void]$invoicePrices[$id].Add(@{ price = [double]$r.Prix; rate = [string]$r.IDTauxChange; on = $r.DATE })
        }
    }
    # The last price each supplier gave for a material (in the supplier's currency), and the value of the material sheet.
    $supplierPrices = @{}
    if ($Settings.send_prices) {
        $supplierRates = @{}
        foreach ($r in (Invoke-Query 'SELECT IDFournisseur, Code, IDDevise FROM Fournisseur').Rows) { $supplierRates[[string]$r.IDFournisseur] = @{ code = (Text $r.Code); devise = [string]$r.IDDevise } }
        foreach ($r in (Invoke-Query 'SELECT IDMP, IDFournisseur, DernierPrix, SaisiLe, ModifieLe FROM FournisseurMP WHERE DernierPrix > 0').Rows) {
            $sup = $supplierRates[[string]$r.IDFournisseur]; if ($null -eq $sup) { continue }
            $on = $r.ModifieLe; if ($on -isnot [DateTime] -or $on.Year -lt 1990) { $on = $r.SaisiLe }
            $supplierPrices["$($sup.code)|$($r.IDMP)"] = @{ price = [double]$r.DernierPrix; devise = $sup.devise; on = $on }
            if (-not $supplierPrices.ContainsKey("*|$($r.IDMP)")) { $supplierPrices["*|$($r.IDMP)"] = $supplierPrices["$($sup.code)|$($r.IDMP)"] }
        }
    }
    # The price of a lot: its order line; else the last invoice of the material up to its reception, else its last invoice;
    # else the last price of its supplier (or of any supplier); else the value of the material sheet.
    $priceOf = {
        param($number, $mpId, $receivedOn, $supplier)
        $p = $orderPrices["$number|$mpId"]
        if ($null -ne $p) { return $p }
        $list = $invoicePrices[[string]$mpId]
        if ($null -ne $list) {
            $best = $null
            foreach ($i in $list) { if ($i.on -is [DateTime] -and $receivedOn -is [DateTime] -and $i.on -gt $receivedOn) { break }; $best = $i }
            if ($null -eq $best) { $best = $list[$list.Count - 1] }
            return $best
        }
        $s = $supplierPrices["$supplier|$mpId"]; if ($null -eq $s) { $s = $supplierPrices["*|$mpId"] }
        if ($null -ne $s) { return @{ price = $s.price; currency = [string]$Settings.currencies.($s.devise) } }
        $value = [double]0; if ($mp.ContainsKey([string]$mpId) -and $mp[[string]$mpId].Valeur -isnot [DBNull]) { $value = [double]$mp[[string]$mpId].Valeur }
        if ($value -gt 0) { return @{ price = $value; currency = '' } }
        return $null
    }
    $received = @{}
    foreach ($m in (Invoke-Query "SELECT m.IDMP, m.Qtte, m.DATE, l.IDMP_Lot, l.NumLot, s.Code AS supplier FROM MvtStock m LEFT JOIN MP_Lot l ON l.IDMP_Lot = m.IDMP_Lot LEFT JOIN Fournisseur s ON s.IDFournisseur = l.IDFournisseur WHERE m.TYPE = 1 AND m.IDMP_Lot > 0 AND m.DATE >= $SinceSql").Rows) {
        if (-not $mp.ContainsKey([string]$m.IDMP)) { continue }
        $key = "$($m.IDMP)|$($m.IDMP_Lot)"
        if (-not $received.ContainsKey($key)) { $received[$key] = @{ row = $m; qty = 0.0; first = $m.DATE } }
        $received[$key].qty += [double]$m.Qtte
        if ($m.DATE -is [DateTime] -and $m.DATE -lt $received[$key].first) { $received[$key].first = $m.DATE }
    }
    foreach ($entry in $received.Values) {
        $m = $entry.row
        $material = & $materialRef $m.IDMP
        $batch = Text $m.NumLot; if ($batch -eq '') { $batch = 'LOT-' + $m.IDMP_Lot }
        $supplier = Text $m.supplier; if ($supplier -eq '' -and $orders.ContainsKey((Text $m.NumLot))) { $supplier = $orders[(Text $m.NumLot)] }
        $price = ''; $currency = ''
        $p = $null; if ($Settings.send_prices -and -not (& $clientSupplied $m.IDMP)) { $p = & $priceOf (Text $m.NumLot) $m.IDMP $entry.first $supplier }
        if ($null -ne $p) {
            $price = Text $p.price
            if ($p.ContainsKey('currency') -and $p.currency) { $currency = $p.currency }
            elseif ($p.ContainsKey('rate') -and $currencies.ContainsKey($p.rate)) { $currency = $currencies[$p.rate] }
            elseif ($Settings.default_currency) { $currency = [string]$Settings.default_currency }
            else { $price = '' }
        }
        [void]$rows.received_lots.Add([ordered]@{ material = $material; batch_number = $batch; supplier = $supplier; received_on = (Day $entry.first)
            batch_quantity = (Text $entry.qty); unit_price = $price; currency = $currency; external_reference = ('HF-LOT-' + $m.IDMP_Lot) })
    }

    # Spreads (matelas) of the cutting room: the OF whose sizes they cut (else the OF of their cut order), the fabric,
    # the length of a layer, the plies, the laize.
    $spreadOf = @{}
    $weights = @{}
    $laizes = @{}   # IDMP -> the laizes its spreads were laid at
    foreach ($d in (Invoke-Query "SELECT d.IDMatela, d.IDOFabrication, d.Qtte FROM DetTailleMatela d JOIN Matelas m ON m.IDMatela = d.IDMatela WHERE d.IDOFabrication > 0 AND m.DATE >= $SinceSql").Rows) {
        $key = "$($d.IDMatela)|$($d.IDOFabrication)"
        $weights[$key] = [double]$weights[$key] + [double]$d.Qtte + 0.001
        $best = $spreadOf[[string]$d.IDMatela]
        if ($null -eq $best -or $weights[$key] -gt $weights["$($d.IDMatela)|$best"]) { $spreadOf[[string]$d.IDMatela] = [string]$d.IDOFabrication }
    }
    $cutOrderOf = @{}
    foreach ($o in (Invoke-Query 'SELECT IDOrdreCoupe, IDOFabrication FROM OrdreCoupeOF ORDER BY IDOrdreCoupeOF').Rows) { if (-not $cutOrderOf.ContainsKey([string]$o.IDOrdreCoupe)) { $cutOrderOf[[string]$o.IDOrdreCoupe] = [string]$o.IDOFabrication } }
    foreach ($s in (Invoke-Query "SELECT IDMatela, NumMatela, IDMP, NbrPlies, Longeur, Largeur, DATE, IDOrdreCoupe, Observations FROM Matelas WHERE DATE >= $SinceSql ORDER BY IDMatela").Rows) {
        $of = $spreadOf[[string]$s.IDMatela]; if ($null -eq $of) { $of = $cutOrderOf[[string]$s.IDOrdreCoupe] }
        if ($null -eq $of -or -not $ofs.ContainsKey($of)) { continue }
        $length = [double]$s.Longeur; $plies = [int]$s.NbrPlies
        if ($length -le 0 -or $length -gt 100 -or $plies -lt 1 -or -not $mp.ContainsKey([string]$s.IDMP)) { continue }
        # A spread is laid in a fabric counted in metres.
        if ((Unit (Text $mp[[string]$s.IDMP].Unite) ([int]$mp[[string]$s.IDMP].IDMPFamille)) -ne 'm') { continue }
        # The laize is kept in metres, sometimes typed in centimetres (159 for 1.59 m): no fabric is 5 m wide.
        $width = ''; if ($s.Largeur -isnot [DBNull] -and [double]$s.Largeur -gt 0) { $laize = [double]$s.Largeur; if ($laize -le 5) { $laize = $laize * 100 }; $width = Text ([math]::Round($laize, 2)) }
        if ($width -ne '') { if (-not $laizes.ContainsKey([string]$s.IDMP)) { $laizes[[string]$s.IDMP] = New-Object Collections.Generic.List[double] }; $laizes[[string]$s.IDMP].Add([double]$width) }
        $note = (Text $s.NumMatela); if ((Text $s.Observations) -ne '') { $note = ($note + ' - ' + (Text $s.Observations)) }; if ($note.Length -gt 500) { $note = $note.Substring(0, 500) }
        [void]$rows.spreads.Add([ordered]@{ manufacturing_order = $ofs[$of]; material = (& $materialRef $s.IDMP); length_m = (Text ([math]::Round($length, 3))); layers_planned = [string]$plies
            layers_done = [string]$plies; width_cm = $width; cut_on = (Day $s.DATE); notes = $note; external_reference = ('HF-MTL-' + $s.IDMatela) })
    }

    # Subcontracting: what the OF pays its subcontractor, the price of a piece times the pieces it shipped (money: only
    # when prices are sent). One expense per OF and subcontracting order.
    if ($Settings.send_prices -and $ofIn -ne '') {
        $subcontracted = [ordered]@{}
        # Subcontractors left out: the company's own workshop is not an expense.
        $ownWorkshops = @(); if ($null -ne $Settings.subcontracting) { $ownWorkshops = @($Settings.subcontracting.exclude_tiers | ForEach-Object { [int]$_ }) }
        foreach ($d in (Invoke-Query "SELECT d.IDOFabrication, d.Prix, c.Commande, c.DATE, c.IDTauxChange, c.IDTiers, t.Tiers FROM DetailCmdSSTraitance d JOIN CmdSSTraitance c ON c.IDCmdSSTraitance = d.IDCmdSSTraitance LEFT JOIN Tiers t ON t.IDTiers = c.IDTiers WHERE d.Prix > 0 AND d.IDOFabrication IN ($ofIn) ORDER BY d.IDDetailCmdSSTraitance").Rows) {
            $of = [string]$d.IDOFabrication
            if (-not $ofs.ContainsKey($of) -or $null -eq $boxed[$of] -or $boxed[$of].pieces -le 0 -or $ownWorkshops -contains [int]$d.IDTiers) { continue }
            $order = Text $d.Commande; if ($order -eq '') { $order = 'SST' }
            $key = "$of|$order"
            if (-not $subcontracted.Contains($key)) { $subcontracted[$key] = @{ of = $of; order = $order; price = 0.0; on = $d.DATE; rate = [string]$d.IDTauxChange; who = (Text $d.Tiers) } }
            $subcontracted[$key].price += [double]$d.Prix
        }
        foreach ($e in $subcontracted.Values) {
            $pieces = [int][math]::Round($boxed[$e.of].pieces)
            $currency = [string]$Settings.default_currency; if ($currencies.ContainsKey($e.rate)) { $currency = $currencies[$e.rate] }
            $what = 'Sous-traitance'; if ($e.who -ne '') { $what = "Sous-traitance $($e.who)" }
            $description = "$what : $pieces pièces expédiées × $(Text $e.price)"; if ($description.Length -gt 191) { $description = $description.Substring(0, 191) }
            $reference = $e.order; if ($reference.Length -gt 80) { $reference = $reference.Substring(0, 80) }
            [void]$rows.expenses.Add([ordered]@{ manufacturing_order = $ofs[$e.of]; reference = $reference; description = $description
                amount = (Text ([math]::Round($e.price * $pieces, 3))); category = 'subcontracting'; incurred_on = (Day $e.on); currency = $currency })
        }
    }

    # Offcuts put in the waste store: one lot each, its fabric and how much of it, not weighed yet.
    $w = $Settings.waste
    $stores = (@($w.stores) | ForEach-Object { [int]$_ }) -join ', '
    $types = (@($w.movement_types) | ForEach-Object { [int]$_ }) -join ', '
    $offcuts = @()
    if ($stores -eq '' -or $types -eq '') { Write-Log 'No waste store or movement type chosen (waste.stores, waste.movement_types): no offcut is sent.' 'WARN' }
    else { $offcuts = (Invoke-Query "SELECT m.IDMvtStock, m.IDMP, m.Qtte, m.DATE, c.NumConteneur, c.IDOFabrication, l.NumLot FROM MvtStock m LEFT JOIN MP_Conteneur c ON c.IDMP_Conteneur = m.IDMP_Conteneur LEFT JOIN MP_Lot l ON l.IDMP_Lot = c.IDMP_Lot WHERE m.TYPE IN ($types) AND m.IDMagasin IN ($stores) AND m.DATE >= $SinceSql ORDER BY m.IDMvtStock").Rows }
    foreach ($m in $offcuts) {
        if ([double]$m.Qtte -le 0) { continue }
        $material = & $materialRef $m.IDMP
        $unit = ''; if ($null -ne $material) { $unit = Unit (Text $mp[[string]$m.IDMP].Unite) ([int]$mp[[string]$m.IDMP].IDMPFamille) }
        $of = ''; if ($ofs.ContainsKey([string]$m.IDOFabrication)) { $of = $ofs[[string]$m.IDOFabrication] }
        $note = (('Coupon ERP, rouleau ' + (Text $m.NumConteneur) + ', lot ' + (Text $m.NumLot)).Trim(', '))
        [void]$rows.waste_lots.Add([ordered]@{ site = [string]$w.site; zone = [string]$w.zone; waste_type = [string]$w.waste_type; material = $(if ($null -eq $material) { '' } else { $material })
            material_quantity = $(if ($null -eq $material) { '' } else { Text $m.Qtte }); material_unit = $unit; weight_estimated = 'oui'; generated_at = (Day $m.DATE); manufacturing_order = $of
            notes = $note; external_reference = ('HF-MVT-' + $m.IDMvtStock) })
    }

    # The grammage of a fabric, when its name or composition gives it ("CORDURA 245g", "60GR", "250g/m²"); else the one of the
    # same quality of the supplier, the fabric's other colours ("EN080-75-148" and "EN080-87-148": EN080).
    $grams = '(\d{2,3}(?:[.,]\d+)?)\s*(?:G|GR|GRS|GRM|GSM|GRAMMES?)(?:\s*/\s*M\s*[²2]?)?(?![A-Z])'
    $quality = '^\s*([A-Z]{2}\d{3})-'
    $gsm = @{}; $byQuality = @{}
    foreach ($id in $mp.Keys) {
        $r = $mp[$id]
        if ([int]$r.IDMPFamille -ne [int]$Settings.fabric_family) { continue }
        if (((Text $r.Description) + ' ' + (Text $r.Composition)).ToUpper() -match $grams) {
            $value = [double]$Matches[1].Replace(',', '.')
            if ($value -ge 20 -and $value -le 800) {
                $gsm[$id] = $value
                if ((Text $r.Description).ToUpper() -match $quality) { if (-not $byQuality.ContainsKey($Matches[1])) { $byQuality[$Matches[1]] = @() }; $byQuality[$Matches[1]] += $value }
            }
        }
    }
    foreach ($id in $mp.Keys) {
        if ($gsm.ContainsKey($id) -or [int]$mp[$id].IDMPFamille -ne [int]$Settings.fabric_family) { continue }
        if ((Text $mp[$id].Description).ToUpper() -match $quality -and $byQuality.ContainsKey($Matches[1])) { $gsm[$id] = [math]::Round(($byQuality[$Matches[1]] | Measure-Object -Average).Average) }
    }

    # Else a typical grammage of its sub-family (a lining, an interlining, a knit…), sent as an estimate: the one a person gives in
    # DivaWaste replaces it, and is never replaced by it.
    $typical = @{ '1' = 80; '2' = 380; '3' = 40; '4' = 100; '5' = 180; '6' = 300; '7' = 240; '8' = 200; '21' = 250; '24' = 200; '33' = 350; '39' = 120
        '40' = 100; '41' = 300; '54' = 200; '57' = 400; '58' = 150; '94' = 180; '107' = 150; '108' = 200 }
    $typicalDefault = 200
    if ($null -ne $Settings.typical_grammage) {
        if ($null -ne $Settings.typical_grammage.by_subfamily) { foreach ($p in $Settings.typical_grammage.by_subfamily.PSObject.Properties) { $typical[[string]$p.Name] = [double]$p.Value } }
        if ($null -ne $Settings.typical_grammage.default) { $typicalDefault = [double]$Settings.typical_grammage.default }
    }

    # The materials: those the rest uses, or every one of the families chosen.
    foreach ($id in $mp.Keys | Sort-Object { [int]$_ }) {
        if ($Settings.materials_scope -ne 'all' -and -not $needed.ContainsKey($id)) { continue }
        $r = $mp[$id]
        $family = [int]$r.IDMPFamille
        $nature = ''; if ($Settings.natures.([string]$family)) { $nature = [string]$Settings.natures.([string]$family) }
        $wasteType = ''; if ($family -eq [int]$Settings.fabric_family) { $wasteType = [string]$w.waste_type }
        $name = Text $r.Description; if ($name -eq '') { $name = Text $r.CodeMP }
        # The width of a fabric, when its sheet gives one ("137CM", "140/145": the first figure).
        # Else the laize it is cut at (the most common of its spreads), else the one its name ends with ("TS140-75-140", "157CM").
        $width = ''
        $fabric = $family -eq [int]$Settings.fabric_family
        if ($fabric -and (Text $r.Dimensions) -match '^\s*(\d{2,3}(?:[.,]\d+)?)') { $width = $Matches[1].Replace(',', '.') }
        elseif ($fabric -and $laizes.ContainsKey($id)) { $width = Text (@($laizes[$id] | Group-Object | Sort-Object Count -Descending)[0].Group[0]) }
        elseif ($fabric -and ((Text $r.Description).ToUpper() -match '^\s*[A-Z]{2}\d{3}-[^-\s]+-(\d{2,3})\b' -or (Text $r.Description).ToUpper() -match '\b(\d{2,3})\s*CM\b') -and [int]$Matches[1] -ge 80 -and [int]$Matches[1] -le 330) { $width = $Matches[1] }
        $grammage = ''; $estimated = ''
        if ($gsm.ContainsKey($id)) { $grammage = Text $gsm[$id]; $estimated = 'non' }
        elseif ($fabric -and (Unit (Text $r.Unite) $family) -eq 'm') {
            $grammage = Text $(if ($typical.ContainsKey([string]$r.IDMPSFamille)) { $typical[[string]$r.IDMPSFamille] } else { $typicalDefault }); $estimated = 'oui'
        }
        # Supplied by the client, or bought: then at what it was last paid (its last purchase invoice, else its last purchase
        # order, else its supplier's last price), in the currency of that document.
        $client = ''; if ([string]$Settings.client_supplied -ne 'none') { $client = $(if (& $clientSupplied $id) { 'oui' } else { 'non' }) }
        $refPrice = ''; $refCurrency = ''; $refOn = ''; $refSource = ''
        if ($Settings.send_prices -and $bought.ContainsKey($id)) {
            $p = $null
            if ($invoicePrices.ContainsKey($id)) { $p = $invoicePrices[$id][$invoicePrices[$id].Count - 1]; $refSource = 'invoice' }
            elseif ($orderLatest.ContainsKey($id)) { $p = $orderLatest[$id]; $refSource = 'order' }
            elseif ($supplierPrices.ContainsKey("*|$id")) { $s = $supplierPrices["*|$id"]; $p = @{ price = $s.price; currency = [string]$Settings.currencies.($s.devise); on = $s.on }; $refSource = 'supplier' }
            if ($null -ne $p) {
                $refCurrency = [string]$Settings.default_currency
                if ($p.ContainsKey('currency') -and $p.currency) { $refCurrency = $p.currency } elseif ($p.ContainsKey('rate') -and $currencies.ContainsKey($p.rate)) { $refCurrency = $currencies[$p.rate] }
                if ($refCurrency -ne '') { $refPrice = ([math]::Round([double]$p.price, 6)).ToString($Invariant); $refOn = Day $p.on } else { $refSource = '' }
            } else { $refSource = '' }
        }
        [void]$rows.materials.Add([ordered]@{ reference = (Reference 'materials' $id (Text $r.CodeMP) 'MP-'); name = $name; category = (Text $r.Famille); nature = $nature
            unit = (Unit (Text $r.Unite) $family); supplier = (Text $r.supplier); waste_type = $wasteType; width_cm = $width
            grammage_gsm = $grammage; grammage_estimated = $estimated; supplied_by_client = $client
            reference_price = $refPrice; reference_price_currency = $refCurrency; reference_price_on = $refOn; reference_price_source = $refSource })
    }
    return $rows
}

# ---------------------------------------------------------------------------------------------------------------------
# What is sent

function Fingerprint($Row) {
    $sha = [Security.Cryptography.SHA1]::Create()
    $bytes = [Text.Encoding]::UTF8.GetBytes((@($Row.Values) -join [char]31))
    return [BitConverter]::ToString($sha.ComputeHash($bytes)).Replace('-', '').Substring(0, 20)
}

function KeyOf([string]$Target, $Row) { return (@($Keys[$Target] | ForEach-Object { $Row[$_] }) -join '|') }

function Write-Csv([string]$Path, [string]$Target, $Rows) {
    $quote = { param($v) '"' + ([string]$v).Replace('"', '""') + '"' }
    $lines = New-Object Collections.Generic.List[string]
    $lines.Add((@($Fields[$Target] | ForEach-Object { & $quote $_ }) -join ','))
    foreach ($row in $Rows) { $lines.Add((@($Fields[$Target] | ForEach-Object { & $quote $row[$_] }) -join ',')) }
    [IO.File]::WriteAllLines($Path, $lines, (New-Object Text.UTF8Encoding $true))
}

function Send-File([string]$Target, [string]$Path, [bool]$Check) {
    Add-Type -AssemblyName System.Net.Http
    [Net.ServicePointManager]::SecurityProtocol = [Net.SecurityProtocolType]::Tls12
    $client = New-Object Net.Http.HttpClient
    $client.Timeout = [TimeSpan]::FromMinutes(15)
    $client.DefaultRequestHeaders.Authorization = New-Object Net.Http.Headers.AuthenticationHeaderValue('Bearer', $script:ApiKey)
    $client.DefaultRequestHeaders.Accept.Add((New-Object Net.Http.Headers.MediaTypeWithQualityHeaderValue 'application/json'))
    try {
        $form = New-Object Net.Http.MultipartFormDataContent
        $form.Add((New-Object Net.Http.StringContent $Target), 'target')
        $form.Add((New-Object Net.Http.StringContent $(if ($Check) { '1' } else { '0' })), 'dry_run')
        for ($i = 0; $i -lt $Fields[$Target].Count; $i++) { $form.Add((New-Object Net.Http.StringContent ([string]$i)), "mapping[$($Fields[$Target][$i])]") }
        $file = New-Object Net.Http.ByteArrayContent -ArgumentList (, [IO.File]::ReadAllBytes($Path))
        $file.Headers.ContentType = [Net.Http.Headers.MediaTypeHeaderValue]::Parse('text/csv')
        $form.Add($file, 'file', "$Target.csv")
        $response = $client.PostAsync(([string]$Settings.divawaste.url).TrimEnd('/') + '/api/v1/production/imports/run', $form).Result
        $body = $response.Content.ReadAsStringAsync().Result
        if (-not $response.IsSuccessStatusCode) {
            $detail = $body; if ($detail.Length -gt 600) { $detail = $detail.Substring(0, 600) }
            throw "DivaWaste answered $([int]$response.StatusCode) for $Target : $detail"
        }
        return ($body | ConvertFrom-Json).data
    } finally { $client.Dispose() }
}

# ---------------------------------------------------------------------------------------------------------------------
# The run

$started = Get-Date
$selected = $Targets
if ($Only) { $selected = @($Targets | Where-Object { ($Only -join ',').Split(',') -contains $_ }) }
if (-not $Settings.send_prices) {
    $Fields.received_lots = @('material', 'batch_number', 'supplier', 'received_on', 'batch_quantity', 'external_reference')
    $Fields.materials = @($Fields.materials | Where-Object { $_ -notlike 'reference_price*' })
}
$mode = 'send'; if ($Export) { $mode = 'export' } elseif ($DryRun) { $mode = 'check' }
Write-Log "Run ($mode) of $($selected -join ', ') from $($h.server):$($h.port)/$($h.database), since $($Settings.since)"

try {
    $Connection.Open()
    $all = Read-Erp
} finally { $Connection.Close() }
Write-Log ('Read from the ERP: ' + (($Targets | ForEach-Object { "$_ $($all[$_].Count)" }) -join ', '))

if (-not $Export) { $script:ApiKey = Get-ApiKey }
$ExportDir = Join-Path $Base 'export'
if ($Export) { New-Item -ItemType Directory -Force $ExportDir | Out-Null }
$chunk = [int]$Settings.chunk_rows; if ($chunk -lt 100) { $chunk = 2000 }
$failed = $false
$Sending = New-Object 'Collections.Generic.HashSet[string]' ([StringComparer]::OrdinalIgnoreCase)

foreach ($target in $selected) {
    $sent = Read-State $target
    $changed = New-Object Collections.ArrayList
    foreach ($row in $all[$target]) {
        if ($Full -or $Export -or $sent[(KeyOf $target $row)] -ne (Fingerprint $row)) { [void]$changed.Add($row) }
    }
    if ($changed.Count -eq 0) { Write-Log "$target : nothing changed"; continue }
    if ($Export) {
        $path = Join-Path $ExportDir "$target.csv"
        Write-Csv $path $target $changed
        Write-Log "$target : $($changed.Count) line(s) written to $path"
        continue
    }
    $totals = @{ created = 0; updated = 0; unchanged = 0; errors = 0; waiting = 0 }
    $refusals = New-Object Collections.Generic.List[string]
    for ($start = 0; $start -lt $changed.Count; $start += $chunk) {
        $part = @($changed[$start..([math]::Min($start + $chunk, $changed.Count) - 1)])
        $path = Join-Path $env:TEMP ("divawaste-$target-" + [guid]::NewGuid().ToString('N') + '.csv')
        Write-Csv $path $target $part
        try {
            $result = Send-File $target $path $DryRun.IsPresent
        } catch {
            Write-Log $_.Exception.Message 'ERROR'
            $failed = $true
            break
        } finally { Remove-Item $path -ErrorAction SilentlyContinue }
        $bad = @{}
        foreach ($e in @($result.errors)) {
            if ($null -eq $e) { continue }
            $row = $part[[int]$e.line - 2]
            $bad[[int]$e.line - 2] = $true
            $key = KeyOf $target $row
            # A check writes nothing: a line naming a material, an article or an OF that this same run sends before it
            # is not refused, it waits for it (the real send creates them first, in order).
            $quoted = @([regex]::Matches([string]$e.message, '[«"“]\s*([^»"”]+?)\s*[»"”]') | ForEach-Object { $_.Groups[1].Value })
            if ($DryRun -and @($quoted | Where-Object { $Sending.Contains($_) }).Count -gt 0) {
                $totals.waiting++
                $refusals.Add('"' + $key.Replace('"', '""') + '";"waits";"' + ([string]$e.message).Replace('"', '""') + '"')
                continue
            }
            $totals.errors++
            $refusals.Add('"' + $key.Replace('"', '""') + '";"refused";"' + ([string]$e.message).Replace('"', '""') + '"')
            if ($totals.errors -le $LoggedRefusals) { Write-Log ("$target line " + $key + ' : ' + $e.message) 'WARN' }
        }
        foreach ($k in 'created', 'updated', 'unchanged') { $totals[$k] += [int]$result.$k }
        if (-not $DryRun) {
            # Kept as sent only when DivaWaste took it: a refused line goes again next time.
            for ($i = 0; $i -lt $part.Count; $i++) { if (-not $bad.ContainsKey($i)) { $sent[(KeyOf $target $part[$i])] = (Fingerprint $part[$i]) } }
            Save-State $target $sent
        }
    }
    Write-Log ("$target : $($changed.Count) line(s) " + $(if ($DryRun) { 'checked' } else { 'sent' }) + " - created $($totals.created), updated $($totals.updated), unchanged $($totals.unchanged), refused $($totals.errors)" +
        $(if ($totals.waiting -gt 0) { ", waiting $($totals.waiting) (they name what this check sends but does not write: they go through on the real send)" } else { '' }))
    if ($refusals.Count -gt 0) {
        $list = Join-Path $LogDir "refused-$target.csv"
        try { [IO.File]::WriteAllLines($list, @('"line";"status";"reason"') + $refusals.ToArray(), (New-Object Text.UTF8Encoding $true)) } catch { }
        if ($totals.errors -gt $LoggedRefusals) { Write-Log ("$target : $($totals.errors - $LoggedRefusals) more refused line(s), all of them in $list") 'WARN' }
    }
    # What the next targets may name: the lines this run sends of this one.
    if ($Names.ContainsKey($target)) { foreach ($row in $changed) { [void]$Sending.Add([string]$row[$Names[$target]]) } }
}
if (-not $DryRun -and -not $Export) { Save-State 'references' $References }
Write-Log ('Done in ' + [int]((Get-Date) - $started).TotalSeconds + ' s' + $(if ($failed) { ', with errors' } else { '' }))
if ($failed) { exit 1 }
