<?php

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use YSiteKit\Audit\AuditLog;
use YSiteKit\Privacy\DataExportController;
use YSiteKit\Privacy\DataExporter;
use YSiteKit\Privacy\ErasureScope;

class DataExportTestUser extends User
{
    protected $table = 'users';

    protected $guarded = [];

    protected $hidden = ['password', 'remember_token'];
}

beforeEach(function () {
    $this->loadLaravelMigrations();
    foreach (['email_logs', 'audit_logs'] as $table) {
        (require __DIR__."/../../database/migrations/create_{$table}_table.php")->up();
    }
    Schema::table('users', fn (Blueprint $table) => $table->text('two_factor_secret')->nullable());
    Schema::create('bookings', function (Blueprint $table) {
        $table->id();
        $table->foreignId('user_id')->nullable();
        $table->string('email')->nullable();
        $table->string('place');
    });
    config([
        'y-site-kit.modules' => ['data-export', 'audit'],
        'auth.providers.users.model' => DataExportTestUser::class,
    ]);
    Storage::fake('local');
    Storage::fake('public');
    app()->setLocale('sk');
    DataExporter::forgetParts();

    $this->user = DataExportTestUser::create(['name' => 'Eva', 'email' => 'Eva@Example.com', 'password' => Hash::make('x'), 'two_factor_secret' => 'SECRET']);
    $this->admin = DataExportTestUser::create(['name' => 'Admin', 'email' => 'admin@example.com', 'password' => Hash::make('x')]);
    $this->stranger = DataExportTestUser::create(['name' => 'Jan', 'email' => 'jan@example.com', 'password' => Hash::make('x')]);

    DB::table('email_logs')->insert([
        ['to' => 'eva@example.com', 'notification_class' => 'Welcome', 'subject' => 'Vitajte', 'sent_at' => '2026-12-01 10:00:00'],
        ['to' => 'jan@example.com', 'notification_class' => 'Welcome', 'subject' => 'Vitajte', 'sent_at' => '2026-12-01 10:00:00'],
    ]);
    DB::table('sessions')->insert(['id' => 's1', 'user_id' => $this->user->id, 'ip_address' => '1.2.3.4', 'user_agent' => 'Firefox', 'payload' => '', 'last_activity' => 1_800_000_000]);
    DB::table('audit_logs')->insert([
        ['user_id' => $this->user->id, 'user_name' => 'Eva', 'action' => 'login', 'subject_type' => 'DataExportTestUser', 'subject_id' => $this->user->id, 'subject_label' => 'Eva', 'ip' => '1.2.3.4', 'created_at' => '2026-12-02 10:00:00'],
        ['user_id' => $this->user->id, 'user_name' => 'Eva', 'action' => 'updated', 'subject_type' => 'Article', 'subject_id' => 5, 'subject_label' => 'Jan Novák - rozhovor', 'ip' => '1.2.3.4', 'created_at' => '2026-12-03 10:00:00'],
    ]);
    DB::table('bookings')->insert([
        ['user_id' => $this->user->id, 'email' => null, 'place' => 'Tatry'],
        ['user_id' => null, 'email' => 'EVA@example.com', 'place' => 'Pieniny'],
        ['user_id' => $this->stranger->id, 'email' => 'jan@example.com', 'place' => 'Orava'],
    ]);
    Storage::disk('public')->put('avatars/eva.jpg', 'JPEG');

    DataExporter::part('bookings',
        fn (ErasureScope $scope) => $scope->rows('bookings')->orderBy('id')->get(['place'])->map(fn ($row) => (array) $row)->all(),
        fn (ErasureScope $scope) => [['disk' => 'public', 'path' => 'avatars/eva.jpg', 'name' => 'avatar.jpg'], ['disk' => 'public', 'path' => 'avatars/lost.jpg']],
    );

    Route::middleware('web')->group(function () {
        Route::post('/profil/moje-udaje', [DataExportController::class, 'store']);
        Route::post('/admin/users/{user}/data-export', [DataExportController::class, 'storeFor']);
        Route::get('/data-export/{token}', [DataExportController::class, 'download'])->middleware(['auth', 'signed'])->name('data-export.download');
    });
});

function exportZip(string $token): array
{
    $file = tempnam(sys_get_temp_dir(), 'zip');
    file_put_contents($file, Storage::disk('local')->get(DataExporter::path($token)));
    $zip = new ZipArchive;
    $zip->open($file);
    $entries = [];
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $name = $zip->getNameIndex($i);
        $entries[$name] = $zip->getFromName($name);
    }
    $zip->close();
    unlink($file);

    return $entries;
}

it('collects the person\'s data by part, secrets and other people left out', function () {
    $data = DataExporter::collect($this->user);

    expect(array_keys($data))->toBe(['account', 'emails', 'sessions', 'audit', 'bookings'])
        ->and($data['account'])->toMatchArray(['name' => 'Eva', 'email' => 'Eva@Example.com'])
        ->and($data['account'])->not->toHaveKeys(['password', 'remember_token', 'two_factor_secret'])
        ->and($data['emails'])->toHaveCount(1)
        ->and($data['emails'][0])->toMatchArray(['to' => 'eva@example.com', 'subject' => 'Vitajte'])
        ->and($data['sessions'][0])->toMatchArray(['ip_address' => '1.2.3.4', 'user_agent' => 'Firefox'])
        ->and($data['audit'][0])->toMatchArray(['action' => 'login', 'subject_label' => 'Eva'])
        // What she changed doesn't name the person in the article.
        ->and($data['audit'][1])->toMatchArray(['action' => 'updated', 'subject_type' => 'Article', 'subject_label' => null])
        ->and($data['bookings'])->toBe([['place' => 'Tatry'], ['place' => 'Pieniny']]);
});

it('builds a ZIP of JSON files and the listed files, and audits it', function () {
    $this->actingAs($this->user);

    $token = DataExporter::build($this->user);
    $entries = exportZip($token);

    expect(array_keys($entries))->toBe(['account.json', 'emails.json', 'sessions.json', 'audit.json', 'bookings.json', 'files/bookings/avatar.jpg'])
        ->and(json_decode($entries['bookings.json'], true))->toBe([['place' => 'Tatry'], ['place' => 'Pieniny']])
        ->and($entries['files/bookings/avatar.jpg'])->toBe('JPEG')
        ->and($entries['account.json'])->not->toContain('SECRET')
        ->and(AuditLog::query()->where('action', 'data-exported')->first())
        ->subject_id->toBe($this->user->id)
        ->changes->toMatchArray(['bookings' => ['new' => 2], 'files' => ['new' => 1]]);
});

it('lets the person ask from Profil and download through the signed link', function () {
    $this->freezeSecond();
    $response = $this->actingAs($this->user)->postJson('/profil/moje-udaje')->assertOk();
    $url = $response->json('url');

    expect($url)->toContain('signature=')->and($response->json('expires_at'))->toBe(now()->addDay()->startOfSecond()->toIso8601String());

    $download = $this->actingAs($this->user)->get($url)->assertOk();
    expect($download->headers->get('content-disposition'))->toContain('data-eva-example-com-'.now()->format('Y-m-d').'.zip');

    // Someone else, a broken signature, after the hours (the `signed` middleware: 403).
    $this->actingAs($this->stranger)->get($url)->assertForbidden();
    $this->actingAs($this->user)->get($url.'x')->assertForbidden();
    $this->travel(25)->hours();
    $this->actingAs($this->user)->get($url)->assertForbidden();
    expect(DataExporter::mayDownload(basename(parse_url($url, PHP_URL_PATH)), $this->user))->toBeFalse();
});

it('goes back with the link for an Inertia form, and limits the exports a day', function () {
    config(['y-site-kit.privacy.export_limit' => 2]);

    $this->actingAs($this->user)->from('/profil')->post('/profil/moje-udaje')
        ->assertRedirect('/profil')
        ->assertSessionHas('data_export.url')
        ->assertSessionHas('status', 'Vaše údaje sú pripravené na stiahnutie.');
    $this->actingAs($this->user)->postJson('/profil/moje-udaje')->assertOk();
    $this->actingAs($this->user)->postJson('/profil/moje-udaje')->assertJsonValidationErrors(['data_export' => 'Skúste to znova o 24 h.']);
});

it('lets an admin make the export of another account and download it', function () {
    $url = $this->actingAs($this->admin)->postJson("/admin/users/{$this->user->id}/data-export")->assertOk()->json('url');

    $this->actingAs($this->admin)->get($url)->assertOk();
    $this->actingAs($this->user)->get($url)->assertOk();
    $this->actingAs($this->stranger)->get($url)->assertForbidden();

    expect(AuditLog::query()->where('action', 'data-exported')->first()->user_id)->toBe($this->admin->id);
});

it('prunes the exports after their hours', function () {
    $token = DataExporter::build($this->user);
    touch(Storage::disk('local')->path(DataExporter::path($token, 'json')), now()->subHours(25)->getTimestamp());
    $kept = DataExporter::build($this->user);

    expect(DataExporter::pruneOld())->toBe(1);
    Storage::disk('local')->assertMissing(DataExporter::path($token));
    Storage::disk('local')->assertExists(DataExporter::path($kept));
});

it('exports from the console, also for an address without an account', function () {
    $this->artisan('privacy:export', ['email' => 'EVA@example.com'])->expectsOutputToContain('Account #'.$this->user->id)->assertSuccessful();
    $this->artisan('privacy:export', ['email' => 'guest@example.com'])->expectsOutputToContain('No account')->assertSuccessful();

    config(['y-site-kit.modules' => []]);
    $this->artisan('privacy:export', ['email' => 'eva@example.com'])->assertFailed();
    $this->actingAs($this->user)->postJson('/profil/moje-udaje')->assertNotFound();
});
