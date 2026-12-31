<?php

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use YSiteKit\Audit\Auditable;
use YSiteKit\Audit\AuditLog;
use YSiteKit\Audit\AuditRestoreController;
use YSiteKit\Audit\AuditRestorer;

class AuditRestoreTestPage extends Model
{
    use Auditable, SoftDeletes;

    protected $table = 'pages';

    protected $guarded = [];

    protected $hidden = ['secret'];

    protected function casts(): array
    {
        return ['title' => 'array'];
    }

    public function auditRestoreRules(): array
    {
        return ['slug' => ['required', 'string', 'max:20']];
    }
}

beforeEach(function () {
    $this->loadLaravelMigrations();
    Schema::table('users', fn (Blueprint $table) => $table->boolean('is_superadmin')->default(false));
    Schema::create('pages', function (Blueprint $table) {
        $table->id();
        $table->json('title')->nullable();
        $table->string('slug')->nullable();
        $table->text('content')->nullable();
        $table->string('secret')->nullable();
        $table->boolean('is_published')->default(false);
        $table->timestamps();
        $table->softDeletes();
    });
    (require __DIR__.'/../../database/migrations/create_audit_logs_table.php')->up();
    config([
        'y-site-kit.modules' => ['audit'],
        'auth.providers.users.model' => User::class,
        'y-site-kit.audit_log.restorable' => [AuditRestoreTestPage::class => ['title', 'slug', 'content', 'secret', 'is_published']],
    ]);
    app()->setLocale('sk');
    AuditRestorer::flush();
    $this->admin = User::forceCreate(['name' => 'Jana', 'email' => 'jana@example.test', 'password' => 'x']);
    $this->actingAs($this->admin);

    $this->page = AuditRestoreTestPage::create(['title' => ['sk' => 'O nás', 'cs' => 'O nás'], 'slug' => 'o-nas', 'content' => 'Prvý text', 'is_published' => true]);
    $this->page->update(['title' => ['sk' => 'Kto sme', 'cs' => 'Kdo jsme'], 'content' => 'Druhý text', 'secret' => 's', 'is_published' => false]);
    $this->entry = AuditLog::query()->where('action', 'updated')->latest('id')->first();

    Route::middleware('web')->group(function () {
        Route::get('/admin/audit-log/{entry}/restore', [AuditRestoreController::class, 'preview']);
        Route::post('/admin/audit-log/{entry}/restore', [AuditRestoreController::class, 'store']);
    });
});

afterEach(fn () => AuditRestorer::flush());

it('offers the allowed, stored columns of a change - never a secret or a model not allowed', function () {
    expect(AuditRestorer::restorableAttributes($this->entry))->toBe(['title', 'content', 'is_published'])
        ->and(AuditRestorer::canRestore($this->entry))->toBeTrue();

    config(['y-site-kit.audit_log.restorable' => [AuditRestoreTestPage::class => ['content']]]);
    expect(AuditRestorer::restorableAttributes($this->entry))->toBe(['content']);

    config(['y-site-kit.audit_log.restorable' => []]);
    expect(AuditRestorer::canRestore($this->entry))->toBeFalse()
        ->and(AuditRestorer::canRestore(AuditLog::query()->where('action', 'created')->first()))->toBeFalse();
});

it('puts the old values back as a new change, casts and JSON intact', function () {
    AuditRestorer::restore($this->entry);

    $page = $this->page->fresh();
    $reverted = AuditLog::query()->latest('id')->first();

    expect($page->title)->toBe(['sk' => 'O nás', 'cs' => 'O nás'])
        ->and($page->content)->toBe('Prvý text')
        ->and($page->is_published)->toBeTruthy()
        ->and($page->secret)->toBe('s')
        ->and($reverted->action)->toBe('reverted')
        ->and($reverted->user_id)->toBe($this->admin->id)
        ->and($reverted->changes['content'])->toBe(['old' => 'Druhý text', 'new' => 'Prvý text']);
});

it('restores only the chosen columns, and refuses when nothing would change', function () {
    AuditRestorer::restore($this->entry, ['content']);

    expect($this->page->fresh()->content)->toBe('Prvý text')
        ->and($this->page->fresh()->title)->toBe(['sk' => 'Kto sme', 'cs' => 'Kdo jsme']);

    expect(fn () => AuditRestorer::restore($this->entry, ['content']))->toThrow(ValidationException::class, 'Záznam už má tieto hodnoty.');
});

it('previews each column with the current value and whether it changed since', function () {
    $this->page->update(['content' => 'Tretí text']);

    expect(AuditRestorer::preview($this->entry)['content'])->toBe(['restore' => 'Prvý text', 'current' => 'Tretí text', 'changed_since' => true])
        ->and(AuditRestorer::preview($this->entry)['is_published']['changed_since'])->toBeFalse();
});

it('runs the model\'s rules and the site\'s checks first', function () {
    $this->page->update(['slug' => 'novy']);
    $slugEntry = AuditLog::query()->latest('id')->first();
    $this->page->update(['slug' => 'iny']);
    // An entry whose old slug breaks the rules.
    $slugEntry->update(['changes' => ['slug' => ['old' => '', 'new' => 'novy']]]);

    expect(fn () => AuditRestorer::restore($slugEntry))->toThrow(ValidationException::class);

    AuditRestorer::validating(function (Model $model, array $values) {
        if (($values['content'] ?? null) === 'Prvý text') {
            throw ValidationException::withMessages(['content' => 'Nie.']);
        }
    });
    expect(fn () => AuditRestorer::restore($this->entry))->toThrow(ValidationException::class, 'Nie.')
        ->and($this->page->fresh()->content)->toBe('Druhý text');
});

it('refuses a value the log shortened and a record that is gone', function () {
    $long = str_repeat('Dlhý text. ', 80);
    $this->page->update(['content' => $long]);
    $this->page->update(['content' => 'Krátky']);
    $shortened = AuditLog::query()->latest('id')->first();

    expect(AuditRestorer::restorableAttributes($shortened))->toBe([]);

    $this->page->forceDelete();
    expect(fn () => AuditRestorer::restore($this->entry))->toThrow(ValidationException::class, 'Záznam už neexistuje.');
});

it('restores a trashed record\'s values too', function () {
    $this->page->delete();

    AuditRestorer::restore($this->entry, ['content']);

    expect(AuditRestoreTestPage::withTrashed()->find($this->page->id)->content)->toBe('Prvý text');
});

it('previews and restores through the controller', function () {
    $this->getJson("/admin/audit-log/{$this->entry->id}/restore")
        ->assertOk()
        ->assertJsonPath('attributes.content.restore', 'Prvý text');

    $this->from('/admin/audit-log')->post("/admin/audit-log/{$this->entry->id}/restore", ['only' => ['content']])
        ->assertRedirect('/admin/audit-log')
        ->assertSessionHas('status', 'Staršia verzia AuditRestoreTestPage #'.$this->page->id.' je späť.');

    $this->postJson("/admin/audit-log/{$this->entry->id}/restore", ['only' => ['content']])->assertJsonValidationErrors(['entry']);

    $created = AuditLog::query()->where('action', 'created')->first();
    $this->postJson("/admin/audit-log/{$created->id}/restore")->assertNotFound();
});
