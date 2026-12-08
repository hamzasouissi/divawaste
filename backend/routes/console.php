<?php

use App\Modules\Billing\Actions\ManageSubscription;
use App\Modules\Catalog\Support\ColorCatalogueImporter;
use App\Modules\Catalog\Support\Colors;
use App\Modules\Common\Docs\ApiRoutes;
use App\Modules\Common\Docs\DemoData;
use App\Modules\Contracts\Actions\ManageContracts;
use App\Modules\CustomViews\Support\DivaBiPackage;
use App\Modules\CustomViews\Support\DivaBiToken;
use App\Modules\Identity\Models\User;
use App\Modules\Marketplace\Actions\ManageListings;
use App\Modules\Notifications\Actions\NotifyUsers;
use App\Modules\Notifications\Support\EmailLog;
use App\Modules\Production\Support\ErpFeeds;
use App\Modules\Production\Support\ProductionVolumes;
use App\Modules\Providers\Actions\AlertExpiringAccreditations;
use App\Modules\Providers\Support\OperatorRegistry;
use App\Modules\Reporting\Support\RecurringWork;
use App\Modules\Sites\Actions\EvaluateStockThresholds;
use App\Modules\Tenancy\Models\Company;
use App\Modules\Tenancy\TenantContext;
use Database\Seeders\DemoSeeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Knuckles\Scribe\Scribe;

/*
 * Scheduled tasks (cahier §5: Laravel Scheduler). Each one is also a command so it can be run by hand.
 * `withoutOverlapping` + `onOneServer` keep a task single even with several application servers.
 */
Artisan::command('accreditations:alert', function (AlertExpiringAccreditations $action) {
    $result = $action->handle();
    $this->info("Accreditations: {$result['expiring']} expiring, {$result['expired']} expired.");
})->purpose('M4-02: alert providers and their partners 30 days before an accreditation expires, and at expiry');

Schedule::command('accreditations:alert')->dailyAt('06:00')->withoutOverlapping()->onOneServer();

Artisan::command('authorizations:alert', function (NotifyUsers $notify) {
    $today = now()->startOfDay();
    $sent = 0;
    foreach ([30 => 'notified_30d_at', 7 => 'notified_7d_at'] as $days => $flag) {
        $rows = DB::table('waste_authorizations as a')->join('waste_types as t', 't.id', '=', 'a.waste_type_id')
            ->where('a.is_active', true)->whereNull("a.{$flag}")->whereDate('a.valid_until', '>=', $today)->whereDate('a.valid_until', '<=', $today->copy()->addDays($days))
            // Nothing to say when a later authorisation for the same waste already takes over.
            ->whereNotExists(fn ($query) => $query->from('waste_authorizations as newer')->whereColumn('newer.company_id', 'a.company_id')
                ->whereColumn('newer.waste_type_id', 'a.waste_type_id')->where('newer.is_active', true)->whereColumn('newer.valid_until', '>', 'a.valid_until'))
            ->get(['a.id', 'a.company_id', 'a.reference', 'a.valid_until', 't.name']);
        foreach ($rows as $row) {
            $until = Carbon::parse($row->valid_until);
            $notify->toCompanyPermission((int) $row->company_id, 'pickups.request', 'authorization.expiring_soon', [
                'reference' => $row->reference, 'waste_type' => $row->name, 'date' => $until->format('d/m/Y'), 'days' => max(0, (int) $today->diffInDays($until, false)),
            ], '/compliance/authorizations');
            // Flag set per row, after its notification: a crash in the middle never loses an alert.
            DB::table('waste_authorizations')->where('id', $row->id)->update([$flag => now()]);
            $sent++;
        }
    }
    $this->info("Authorisations: {$sent} alert(s).");
})->purpose('Alert 30 and 7 days before a waste authorisation ends, unless a later one already takes over');

Schedule::command('authorizations:alert')->dailyAt('06:10')->withoutOverlapping()->onOneServer();

Artisan::command('limits:evaluate {--dry-run : List what would be announced and to whom; store nothing, send nothing}', function (TenantContext $context) {
    $dryRun = (bool) $this->option('dry-run');
    // A rehearsal goes through the same code, with the notifications held back and every stored state undone.
    $real = Notification::getFacadeRoot();
    $held = $dryRun ? Notification::fake() : null;
    if ($dryRun) {
        DB::beginTransaction();
    }
    $sites = 0;
    try {
        foreach (Company::query()->whereIn('id', DB::table('sites')->where('is_active', true)->select('company_id'))->orderBy('id')->get() as $company) {
            $sites += $context->runAs($company, function () use ($company) {
                $ids = DB::table('sites')->where('company_id', $company->id)->where('is_active', true)->orderBy('id')->pluck('id');
                // Resolved inside the company: what it reads and whom it tells belong to that company only.
                $ids->each(fn ($siteId) => app(EvaluateStockThresholds::class)->forSite((int) $siteId));

                return $ids->count();
            });
        }
    } finally {
        if ($dryRun) {
            DB::rollBack();
            Notification::swap($real);
        }
    }
    if ($held !== null) {
        $rows = [];
        foreach ($held->sentNotifications() as $byUser) {
            foreach ($byUser as $byClass) {
                foreach ($byClass as $sent) {
                    foreach ($sent as $one) {
                        $rows[] = [$one['notifiable']->email, $one['notification']->type, $one['notification']->params['scope'] ?? '', in_array('mail', $one['channels'], true) ? 'yes' : 'no'];
                    }
                }
            }
        }
        usort($rows, fn (array $a, array $b) => [$a[2], $a[1], $a[0]] <=> [$b[2], $b[1], $b[0]]);
        $this->table(['Recipient', 'Message', 'Limit', 'Email'], $rows);
        $emails = count(array_filter($rows, fn (array $row) => $row[3] === 'yes'));
        $this->info("Dry run: {$sites} site(s) evaluated. ".count($rows).' message(s) would be written for '.count(array_unique(array_column($rows, 0)))." person(s), {$emails} of them also by email. Nothing was stored or sent.");

        return;
    }
    $this->info("Limits: {$sites} site(s) evaluated.");
})->purpose('Compare every site with its limits (zone room and load, site weight, stock limits) and tell people about the states nobody was told about yet. Safe to run again: a state already announced is not announced twice');

// Limits are looked at on every stock movement; this catches what no movement would — a site that was already over
// when the limits were introduced, a limit left unevaluated.
Schedule::command('limits:evaluate')->dailyAt('06:20')->withoutOverlapping()->onOneServer();

Artisan::command('marketplace:expire', function () {
    $this->info('Bourse: '.ManageListings::expireDue().' listing(s) expired.');
})->purpose('Close the listings of the bourse whose closing date passed without a deal: lots back to stock, buyers told');

Schedule::command('marketplace:expire')->hourly()->withoutOverlapping()->onOneServer();

Artisan::command('contracts:alert', function () {
    $this->info('Contracts: '.ManageContracts::alertEnding().' ending within 30 days announced.');
})->purpose('Tell the company and the provider once, 30 days before a contract ends');

Schedule::command('contracts:alert')->dailyAt('06:30')->withoutOverlapping()->onOneServer();

Artisan::command('contracts:remind', function () {
    $this->info('Contracts: '.ManageContracts::remindDue().' pickup(s) due today or tomorrow announced.');
})->purpose('Tell who requests pickups, the day before and on the day, that a contract\'s next pickup is due and none is requested');

Schedule::command('contracts:remind')->dailyAt('06:40')->withoutOverlapping()->onOneServer();

Artisan::command('reports:scheduled', function (RecurringWork $work) {
    $this->info('Scheduled reports: '.$work->scheduledReports().' queued for last month.');
})->purpose('Generate every monthly report someone asked for, on the month before; the requester is notified when it is ready');

Schedule::command('reports:scheduled')->monthlyOn(1, '07:00')->withoutOverlapping()->onOneServer();

Artisan::command('declarations:draft', function (RecurringWork $work) {
    $this->info('Declarations: '.$work->draftDeclarations().' drafted for last year.');
})->purpose('Draft the annual declaration of last year for every site that produced waste, to be reviewed and validated');

Schedule::command('declarations:draft')->yearlyOn(1, 2, '06:40')->withoutOverlapping()->onOneServer();

Artisan::command('production:volumes', function () {
    $companies = DB::table('production_orders')->distinct()->pluck('company_id');
    $companies->each(fn ($companyId) => ProductionVolumes::sync((int) $companyId));
    $this->info("Production volumes: {$companies->count()} company(ies).");
})->purpose('Count the pieces produced per site and month from the finished manufacturing orders');

Schedule::command('production:volumes')->dailyAt('04:30')->withoutOverlapping()->onOneServer();

Artisan::command('production:erp-pull', function (ErpFeeds $feeds) {
    $this->info('ERP exports: '.$feeds->pullAll().' read.');
})->purpose('Read every ERP export a company publishes at an address, with the columns of its last import (G-03)');

// Before the production volumes of the day are counted from what the ERP sent.
Schedule::command('production:erp-pull')->dailyAt('04:00')->withoutOverlapping()->onOneServer();

Artisan::command('colors:import {path : A JSON file of a colour library, or a folder of them} {--collection= : Collection of the file, when its name does not say it} {--source= : Where the data comes from (kept on each colour)} {--dry-run : Read and report, write nothing}', function (ColorCatalogueImporter $importer) {
    $path = (string) $this->argument('path');
    $files = is_dir($path) ? (glob(rtrim($path, '/\\').'/*.json') ?: []) : [$path];
    if ($files === []) {
        $this->error('No JSON file found.');

        return 1;
    }
    $failed = false;
    $rows = [];
    foreach ($files as $file) {
        try {
            $summary = $importer->import($file, $this->option('collection') ?: null, (bool) $this->option('dry-run'), $this->option('source') ? $this->option('source').':'.basename($file) : null);
        } catch (InvalidArgumentException $exception) {
            $this->error($exception->getMessage());
            $failed = true;

            continue;
        }
        $rows[] = [$summary['file'], $summary['collection'], $summary['records'], $summary['inserted'], $summary['updated'], $summary['unchanged'], $summary['duplicates'], $summary['invalid'], $summary['warnings']];
        foreach ($summary['issues'] as $issue) {
            $this->line("  {$summary['file']} {$issue}");
        }
    }
    $this->table(['File', 'Collection', 'Records', 'Inserted', 'Updated', 'Unchanged', 'Duplicates skipped', 'Invalid', 'Warnings'], $rows);
    if ($this->option('dry-run')) {
        $this->comment('Dry run: nothing was written.');
    }

    return $failed ? 1 : 0;
})->purpose('Load a colour library (JSON) into the reference catalogue. Use only data you have the right to use; running it again changes nothing');

Artisan::command('colors:remove-catalogue {--collection= : Only this collection}', function () {
    // Colours that companies took keep their values; they only lose the link to the catalogue.
    $removed = Colors::catalogue()->when($this->option('collection'), fn ($query, $collection) => $query->where('collection', $collection))->delete();
    $this->info("Catalogue: {$removed} colour(s) removed.");
})->purpose('Remove the imported reference catalogue (for example if the right to use it is not confirmed)');

Artisan::command('registry:import-anged {path=database/data/anged/operators.json : The file scripts/anged/extract.py wrote} {--dry-run : Read and report, write nothing}', function (OperatorRegistry $registry) {
    try {
        $path = (string) $this->argument('path');
        $summary = $registry->import(is_file($path) ? $path : base_path($path), (bool) $this->option('dry-run'));
    } catch (InvalidArgumentException $exception) {
        $this->error($exception->getMessage());

        return 1;
    }
    $this->table(['Registry', 'Entries', 'Inserted', 'Updated', 'Unchanged', 'Removed', 'Invalid'], [array_values($summary)]);
    if ($this->option('dry-run')) {
        $this->comment('Dry run: nothing was written.');
    }

    return 0;
})->purpose('Load the lists of authorised waste operators published by ANGed (replaces the previous load; running it again changes nothing)');

Artisan::command('subscriptions:run', function (ManageSubscription $subscriptions) {
    $this->info('Subscriptions: '.json_encode($subscriptions->runDaily()));
})->purpose('M7-04: invoice the periods that ended, apply cancellations, warn before a trial ends and expire it after');

Schedule::command('subscriptions:run')->dailyAt('05:00')->withoutOverlapping()->onOneServer();

/*
 * Local demonstration environment (docs/DEVELOPER_RUNBOOK.md): its own database, rebuilt from scratch with the demo dataset.
 * Refuses to run anywhere else, so it can never empty a real database.
 */
Artisan::command('demo:reset', function () {
    $database = (string) config('database.connections.'.config('database.default').'.database');
    if (! app()->environment('demo') || ! str_contains($database, 'demo')) {
        $this->error("Refused: demo:reset only runs with --env=demo on a database whose name contains \"demo\" (current: {$database}, environment: ".app()->environment().').');

        return 1;
    }

    $connection = config('database.connections.'.config('database.default'));
    $pdo = new PDO("mysql:host={$connection['host']};port={$connection['port']}", $connection['username'], $connection['password']);
    $pdo->exec("CREATE DATABASE IF NOT EXISTS `{$database}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");

    $this->info("Rebuilding {$database} (about a minute)…");
    $this->call('migrate:fresh', ['--seed' => true, '--force' => true]);
    $this->call('db:seed', ['--class' => DemoSeeder::class, '--force' => true]);
    $this->call('cache:clear');
    // The emails kept for reading belonged to the previous dataset.
    File::deleteDirectory(EmailLog::directory());

    $this->newLine();
    $this->info('Demo data ready. Password of every account: '.DemoSeeder::PASSWORD);
    $this->table(['Email', 'Role'], [
        ['admin@divawaste.test', 'Platform administrator'], ['amira@capbon.test', 'Client administrator — Textile du Cap Bon'],
        ['sami@capbon.test', 'Environment manager'], ['leila@capbon.test', 'Workshop operator (Nabeul)'],
        ['direction@capbon.test', 'Management, read-only'], ['audit@capbon.test', 'Auditor'],
        ['karim@sahel-recyclage.test', 'Provider administrator — Recyclage du Sahel'], ['nour@monastir-jeans.test', 'Client administrator — Monastir Jeans Confection'],
        ['(others)', 'Pending, suspended, rejected and expired accounts: docs/TEST_ACCOUNTS.md'],
    ]);

    return 0;
})->purpose('Rebuild the local demonstration database with the demo dataset');

/*
 * First platform administrator (Diva Software staff). Not exposed through the API on purpose.
 */
Artisan::command('platform:create-admin {email} {--first-name=Admin} {--last-name=Plateforme}', function () {
    $password = Str::password(20);
    $user = User::query()->create([
        'first_name' => $this->option('first-name'), 'last_name' => $this->option('last-name'),
        'email' => $this->argument('email'), 'password' => $password,
    ]);
    $user->forceFill(['email_verified_at' => now()])->save();
    $user->assignRole('super_admin');

    $this->info("Platform administrator created: {$user->email}");
    $this->warn("Temporary password (shown once): {$password}");
})->purpose('Create a platform super-administrator');

/*
 * Emails (docs/DEVELOPER_RUNBOOK.md §Emails). Every email the application produces is traced in notification_logs;
 * these two commands show that trace and prove whether the configured mail server accepts a message.
 */
Artisan::command('mail:outbox {--limit=15 : Number of emails listed} {--to= : Only this recipient} {--show= : Print one email (its number in the list)}', function () {
    $transport = (string) config('mail.mailers.'.config('mail.default').'.transport', config('mail.default'));
    $local = in_array($transport, EmailLog::LOCAL_TRANSPORTS, true);
    $this->line('Mail transport: <options=bold>'.$transport.'</>'.($local
        ? ' — emails are generated but NOT delivered to any mailbox. Read them here.'
        : ' ('.config('mail.mailers.'.config('mail.default').'.host').') — emails are handed to that server.'));

    $state = fn (stdClass $row) => match (true) {
        $row->status === 'failed' => 'FAILED',
        in_array($row->transport, EmailLog::LOCAL_TRANSPORTS, true) => 'generated, not delivered',
        default => 'accepted by '.$row->transport,
    };
    $link = function (int $id): ?string {
        $html = is_file(EmailLog::bodyPath($id)) ? (string) file_get_contents(EmailLog::bodyPath($id)) : '';

        return preg_match('~href="('.preg_quote(rtrim((string) config('app.frontend_url'), '/'), '~').'/[^"]+)"~', $html, $match) ? html_entity_decode($match[1]) : null;
    };

    if ($this->option('show') !== null) {
        $row = DB::table('notification_logs')->where('channel', 'mail')->where('id', (int) $this->option('show'))->first();
        if ($row === null) {
            $this->error('No email with this number.');

            return 1;
        }
        $this->table([], [['To', $row->recipient], ['Subject', $row->subject], ['Type', $row->notification_type], ['Transport', $row->transport],
            ['Status', $state($row).($row->error_message ? ' — '.$row->error_message : '')], ['Date (UTC)', $row->created_at], ['Link', $link((int) $row->id) ?? '—'],
            ['HTML file', is_file(EmailLog::bodyPath((int) $row->id)) ? EmailLog::bodyPath((int) $row->id) : '(not kept)']]);
        if (is_file(EmailLog::bodyPath((int) $row->id))) {
            $this->line(trim((string) preg_replace('/\n\s*\n+/', "\n", html_entity_decode(strip_tags((string) preg_replace('~<(style|head)\b.*?</\1>~is', '', (string) file_get_contents(EmailLog::bodyPath((int) $row->id))))))));
        }

        return 0;
    }

    $rows = DB::table('notification_logs')->where('channel', 'mail')
        ->when($this->option('to'), fn ($query, $to) => $query->where('recipient', 'like', '%'.$to.'%'))
        ->orderByDesc('id')->limit(max(1, (int) $this->option('limit')))->get();
    if ($rows->isEmpty()) {
        $this->line('No email produced yet.');

        return 0;
    }

    $this->table(['#', 'Date (UTC)', 'To', 'Subject', 'Status'], $rows->map(fn (stdClass $row) => [$row->id, $row->created_at, $row->recipient, Str::limit((string) $row->subject, 60), $state($row)])->all());
    foreach ($rows as $row) {
        if ($row->status === 'failed') {
            $this->warn("#{$row->id} failed: {$row->error_message}");
        } elseif (($url = $link((int) $row->id)) !== null) {
            $this->line("#{$row->id} {$url}");
        }
    }

    return 0;
})->purpose('List the emails the application produced: recipient, subject, link, and whether they left the server');

Artisan::command('mail:test {email : Address that should receive the test message}', function () {
    $transport = (string) config('mail.mailers.'.config('mail.default').'.transport', config('mail.default'));
    $from = config('mail.from.address');
    try {
        Mail::raw("Ceci est un message de test envoyé par DivaWaste.\nS'il arrive dans votre boîte, l'envoi d'emails est correctement configuré.", fn ($message) => $message
            ->to($this->argument('email'))->subject('DivaWaste — test d\'envoi d\'email'));
    } catch (Throwable $error) {
        $this->error("The mail server refused the message (transport {$transport}): ".$error->getMessage());

        return 1;
    }

    if (in_array($transport, EmailLog::LOCAL_TRANSPORTS, true)) {
        $this->warn("Transport \"{$transport}\": the message was only written locally. Nothing was sent to {$this->argument('email')}.");
        $this->line('Set MAIL_MAILER=smtp and the MAIL_* values of a real mail server to send emails (docs/DEVELOPER_RUNBOOK.md).');

        return 0;
    }

    $this->info("Accepted by the {$transport} server ".config('mail.mailers.'.config('mail.default').'.host')." from {$from}.");
    $this->line("Now check the inbox of {$this->argument('email')}, and its spam folder: acceptance by the server is not delivery to the mailbox.");

    return 0;
})->purpose('Send one test email through the configured mail server and report what the server answered');

/*
 * API documentation (cahier §5). Generated from the route definitions by Scribe (development dependency), then
 * checked against the routes the application really exposes. docs/DEVELOPER_RUNBOOK.md §API documentation.
 */
Artisan::command('api:docs', function () {
    if (! class_exists(Scribe::class)) {
        $this->error('Scribe is not installed (development dependency): run "composer install" without --no-dev.');

        return 1;
    }

    $examples = DemoData::available();
    $this->line($examples
        ? 'Demo dataset found: read routes are called for real example answers (each call is rolled back).'
        : 'No demo dataset in this database: routes, parameters and errors are documented, example answers are not. Use --env=demo for them.');
    $this->callSilently('scribe:generate', ['--no-interaction' => true]);

    $generated = storage_path('app/private/scribe');
    if (! is_file("{$generated}/openapi.yaml")) {
        $this->error('Scribe did not produce an OpenAPI file. Run "php artisan scribe:generate -v" to see why.');

        return 1;
    }
    File::ensureDirectoryExists(base_path('docs/api'));
    File::copy("{$generated}/openapi.yaml", base_path('docs/api/openapi.yaml'));
    File::copy("{$generated}/collection.json", base_path('docs/api/postman.json'));

    // The proof that the documentation is the API: every route is in it, and nothing else.
    $documented = ApiRoutes::documented(base_path('docs/api/openapi.yaml'));
    $missing = array_diff(ApiRoutes::exposed(), $documented);
    $unknown = array_diff($documented, ApiRoutes::exposed());
    foreach ($missing as $route) {
        $this->error("Not documented: {$route}");
    }
    foreach ($unknown as $route) {
        $this->error("Documented but not routed: {$route}");
    }

    $this->info(count($documented).' operations documented for '.count(ApiRoutes::exposed()).' API routes.');
    $this->line('OpenAPI 3: docs/api/openapi.yaml — Postman: docs/api/postman.json — HTML: '.rtrim((string) config('app.url'), '/').'/docs (resources/views/scribe).');

    return $missing === [] && $unknown === [] ? 0 : 1;
})->purpose('Generate the API documentation (OpenAPI, Postman, HTML) from the routes and check it covers every route');

// Costs again every waste lot of a raw material (after prices imported outside the application, or once after the
// migration that added the costs). Lots keep their version: the cost is not something they hold.
Artisan::command('lots:costs {--company= : ULID of one company; every company when omitted}', function () {
    $materials = DB::table('raw_materials as m')
        ->when($this->option('company'), fn ($q, $ulid) => $q->join('companies as c', 'c.id', '=', 'm.company_id')->where('c.ulid', strtoupper((string) $ulid)))
        ->pluck('m.id')->map(fn ($id) => (int) $id)->all();
    $count = App\Modules\Waste\Support\LotCost::refreshMaterials($materials);
    $this->info("{$count} lot(s) of ".count($materials).' raw material(s) costed again.');
})->purpose('Waste lots: cost of their material from the batch they were cut from');

// Custom views: writes DivaBI's application package (tables custom views may read, row rules, slots) from the live
// schema, TableClassification, PermissionCatalog and config/divabi.php. Copy the file to DivaBI's applications/divawaste/.
Artisan::command('divabi:package {path? : file to write; standard output when omitted}', function () {
    // Labels of stored values come from the application's own translations (frontend/public/i18n), when present.
    $translations = function (string $locale): ?array {
        $file = base_path("../frontend/public/i18n/{$locale}.json");

        return is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
    };
    $package = DivaBiPackage::build(config('divabi'), fn (string $table) => Schema::getColumnListing($table), $translations);
    $json = json_encode($package, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n";
    $path = $this->argument('path');
    if ($path === null) {
        $this->line($json);

        return;
    }
    File::put($path, $json);
    $readable = count(array_filter($package['entities'], fn (array $entity) => $entity['access'] === 'allow'));
    $this->info("DivaBI package written to {$path}: {$readable} readable tables, ".count($package['slots']).' slots.');
})->purpose('Custom views: generate the DivaBI application package of DivaWaste');

// Custom views: a token of DivaBI for one account, as its screens get one, to create ready-made views on its company's
// behalf (DivaBI's tools/recipe_*.py). Printed alone on the standard output; valid for divabi.token_minutes.
Artisan::command('divabi:token {email : the account} {--company= : ULID of the company, when the account belongs to several}', function (DivaBiToken $tokens, TenantContext $tenant) {
    $user = User::query()->where('email', $this->argument('email'))->first();
    if ($user === null) {
        $this->error('No account with this email.');

        return 1;
    }
    $companies = Company::query()->whereIn('id', DB::table('company_users')->where('user_id', $user->id)->where('status', 'active')->select('company_id'))
        ->when($this->option('company'), fn ($query, $ulid) => $query->where('ulid', strtoupper((string) $ulid)))->get();
    if ($companies->count() !== 1) {
        $this->error($companies->isEmpty() ? 'The account belongs to no active company.' : 'The account belongs to several companies: name one with --company=<ULID>.');

        return 1;
    }
    if (! DivaBiToken::configured()) {
        $this->error('Custom views are off: DIVABI_KEY is empty or shorter than 32 characters.');

        return 1;
    }
    $issued = $tenant->runAs($companies->first(), fn () => $tokens->issue($user));
    if (! array_key_exists('custom_views.manage', $issued['claims']['perms'])) {
        $this->error('This account may not build custom views (custom_views.manage).');

        return 1;
    }
    $this->line($issued['token']);

    return 0;
})->purpose('Custom views: print a DivaBI token of an account, to create ready-made views for its company');
