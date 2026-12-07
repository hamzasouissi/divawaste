# DivaWaste connector for DIVA ERP (HFSQL)

Sends the data of a DIVA ERP database (HFSQL, PC SOFT) to DivaWaste, automatically:

| ERP (HFSQL) | DivaWaste |
|---|---|
| `Fournisseur` | Suppliers |
| `Client` | Clients |
| `MP` + `MP_Famille` (fabric, trims, packaging, raw material families) | Raw materials, with their unit, nature and, for a fabric, its width (`Dimensions`) |
| `Article` + `Nomenclature` (articles of the OFs sent) | Articles and their bill of materials (a material listed twice: quantities added) |
| `OFabrication` (started or created since `since`) | OFs |
| `MvtStock` type 1 + `MP_Lot` (named after its purchase order `CmdAchat`) | Received lots, with the supplier of the order and a price: the order line, else the last purchase invoice (`LigneAchat`) up to the reception, else the supplier's last price (`FournisseurMP`), else the value of the material sheet |
| `MvtStock` types 6, 7 (issues) less 14, 15, 17 (returns), per OF and material | Consumption of the OFs |
| `MvtStock` type 23 into store 18 "MAGASIN VALORISATION DES DECHETS" | Waste lots: the offcut, its fabric and its length, not weighed yet |

It only **reads** the ERP (SELECT) and only **calls out** to DivaWaste (HTTPS, port 443). Nothing to open on the network.
It uses DivaWaste's import API (`POST /api/v1/production/imports/run`), the same one as the import screen: a line already
in DivaWaste is updated, never duplicated, and an offcut already sent (its ERP movement id) is never created twice.

## What is needed

- A Windows machine of the client's network that reaches the HFSQL server (port 4900) and the internet.
- The **HFSQL ODBC driver** (64-bit), from PC SOFT (it comes with the HFSQL Control Center / the WinDev runtime).
- Windows PowerShell 5.1 (standard on Windows 10/11 and Windows Server 2016+).
- In HFSQL: a **read-only user** for the connector (better than `admin`).
- In DivaWaste: an **API key** made by the administrator of the company (*Settings → API keys*). The key acts with the
  rights of the person who made it: production, lot creation on the site of the offcuts, and costs (for the prices).
- In DivaWaste: the **site** that receives the offcuts and the **waste type** they are (for example `CHUTES`).

## Install

1. Copy this folder to the machine, for example `C:\DivaWaste\connector`.
2. Copy `config.example.json` to `config.json` and fill it in (see below).
3. Open PowerShell in the folder and keep the key:
   ```powershell
   powershell -ExecutionPolicy Bypass -File .\DivaWasteConnector.ps1 -SetKey
   ```
   It is stored encrypted for this Windows user on this machine only (`api-key.dat`).
4. Look at what would be sent, without sending anything:
   ```powershell
   powershell -ExecutionPolicy Bypass -File .\DivaWasteConnector.ps1 -Export
   ```
   The files are in `export\`, one per kind of data.
5. Send once and read the log (`logs\connector-<date>.log`):
   ```powershell
   powershell -ExecutionPolicy Bypass -File .\DivaWasteConnector.ps1
   ```
   The first run sends everything since `since` and takes a while; the next ones send only what changed.
6. Schedule it (every 30 minutes by default; asks once for the Windows password of the user):
   ```powershell
   powershell -ExecutionPolicy Bypass -File .\Install-ScheduledTask.ps1 -EveryMinutes 30
   ```

## config.json

| Key | Meaning |
|---|---|
| `hfsql` | Server, port (4900), database (`scoop`), user and password of HFSQL |
| `divawaste.url` | Address of DivaWaste, e.g. `https://greengenius.earth` |
| `since` | The OFs, consumptions, receptions and offcuts from this date on (`yyyy-mm-dd`) |
| `material_families` | `MP_Famille` ids sent as raw materials (1 fabric, 2 trims, 3 packaging, 10 raw material) |
| `fabric_family` | The family of fabrics: a fabric without a unit is in metres, and its offcuts are `waste.waste_type` |
| `natures` | DivaWaste nature of each family (`tissu`, `fil`, `fourniture`, `emballage`, `chimique`, `autre`) |
| `materials_scope` | `used`: only the materials of the articles, OFs, receptions and offcuts sent; `all`: every one of the families |
| `send_prices` | Prices of the received lots (the API key needs the right to see costs) |
| `currencies` | ERP currency id (`Devise`) → ISO code |
| `default_currency` | Currency of a price whose ERP currency is not known |
| `waste.stores` / `waste.movement_types` | The store(s) of waste and the movement type(s) that put offcuts there (18 / 23) |
| `waste.site` / `waste.zone` / `waste.waste_type` | Where the offcuts go in DivaWaste (code or name); no zone: the storage area of the site |
| `chunk_rows` | Lines per call (500 is safe for the server's time limit) |

## Commands

| Command | Does |
|---|---|
| `-SetKey` | Keeps the API key (or set the environment variable `DIVAWASTE_API_KEY`) |
| `-Export` | Writes what would be sent to `export\`, sends nothing |
| `-DryRun` | DivaWaste checks every line and writes nothing (a first check reports the articles of materials not sent yet: normal) |
| `-Only materials,articles` | Only those kinds of data |
| `-Full` | Every line again, not only what changed |

## How it works

- **Only what changed:** each line sent leaves a fingerprint in `state\`. A line DivaWaste refused is sent again next
  time; the reason is in the log (`WARN`). Delete `state\` to send everything again.
- **References:** the ERP sometimes gives one code to several rows (an article in two colours, two OFs with one
  number). The first keeps the code, the others get `code-<ERP id>`; once given, a reference never changes
  (`state\references.json`).
- **Offcuts:** one waste lot per movement into the waste store, with the fabric and its length (`material_quantity`
  in m): DivaWaste prices it from the fabric's received lots and traces it to its fabric. It is not weighed: it is
  weighed in DivaWaste, or its weight is estimated once the fabric has its width and grammage.
- **Not sent:** a line removed from a bill of materials in the ERP stays in DivaWaste; OFs older than `since`.
