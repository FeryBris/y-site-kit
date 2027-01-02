<?php

use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Middleware\ValidatePostSize;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Symfony\Component\HttpKernel\Exception\HttpException;
use YSiteKit\Media\GenerateMediaVariantsJob;
use YSiteKit\Media\HandleTooLargeUploads;
use YSiteKit\Media\ImagePreset;
use YSiteKit\Media\Media;
use YSiteKit\Media\MediaFile;
use YSiteKit\Media\MediaFileService;
use YSiteKit\Media\MediaStatus;
use YSiteKit\Media\MediaUploadSize;
use YSiteKit\Media\MediaUploadType;
use YSiteKit\Media\MediaUsage;
use YSiteKit\Media\MissingMediaFile;
use YSiteKit\Media\PruneMediaOrphans;
use YSiteKit\Media\UploadLimit;
use YSiteKit\Tests\Fixtures\TestMediaOwner;
use YSiteKit\Tests\Fixtures\TestMediaUsage;

beforeEach(function () {
    $this->loadMigrationsFrom(__DIR__.'/../../database/migrations');
    Schema::create('media_owners', function (Blueprint $table) {
        $table->id();
        $table->string('name');
        $table->foreignId('media_file_id')->nullable();
        $table->timestamps();
    });
    config(['y-site-kit.modules' => ['media'], 'queue.default' => 'sync']);
    Storage::fake('public');
    app()->setLocale('sk');
});

function media(): MediaFileService
{
    return app(MediaFileService::class);
}

function pdfUpload(string $name = 'program.pdf'): UploadedFile
{
    return UploadedFile::fake()->createWithContent($name, "%PDF-1.4\n1 0 obj << >> endobj\ntrailer << >>\n%%EOF");
}

function imageRow(array $attributes = []): MediaFile
{
    return MediaFile::create([
        'filename' => 'a.webp', 'original_name' => 'a.jpg', 'mime_type' => 'image/webp', 'extension' => 'webp',
        'path' => 'media/images/a.webp', 'size' => 10, 'original_sha256' => 'abc', 'status' => MediaStatus::Completed,
        ...$attributes,
    ]);
}

it('stores an uploaded image as WebP and makes its variants', function () {
    $image = media()->upload(UploadedFile::fake()->image('Moja Fotka.jpg', 1600, 900))->fresh();

    expect($image)
        ->path->toBe('media/images/moja-fotka.webp')
        ->mime_type->toBe('image/webp')
        ->width->toBe(1600)
        ->height->toBe(900)
        ->status->toBe(MediaStatus::Completed)
        ->and(array_keys($image->variants))->toBe(['thumbnail', 'small', 'medium', 'large', 'preview'])
        ->and($image->variants['thumbnail'])->toMatchArray(['width' => 200, 'height' => 200])
        ->and($image->variants['small'])->toMatchArray(['width' => 400, 'height' => 225])
        ->and($image->variants['large']['width'])->toBe(1600);

    Storage::disk('public')->assertExists($image->path);
    foreach ($image->variants as $variant) {
        Storage::disk('public')->assertExists($variant['path']);
        expect($variant['path'])->toStartWith('media/variants/moja-fotka/')->toEndWith('.webp');
    }
});

it('never makes a variant bigger than the original', function () {
    $image = media()->upload(UploadedFile::fake()->image('small.png', 300, 300))->fresh();

    expect($image->variants['medium']['width'])->toBe(300)
        ->and($image->variants['thumbnail'])->toMatchArray(['width' => 200, 'height' => 200]);
});

it('gives a second upload of the same name its own file', function () {
    $first = media()->upload(UploadedFile::fake()->image('photo.jpg', 100, 100));
    $second = media()->upload(UploadedFile::fake()->image('photo.jpg', 100, 100));

    expect($first->path)->toBe('media/images/photo.webp')
        ->and($second->path)->toBe('media/images/photo-1.webp')
        ->and($second->id)->not->toBe($first->id);
});

it('builds the srcset from the sizes and the focal point as object-position', function () {
    $image = media()->upload(UploadedFile::fake()->image('photo.jpg', 1600, 900))->fresh();
    $image->update(['focal_x' => 30, 'focal_y' => 20]);

    $responsive = $image->responsiveImage();

    expect($responsive['srcset'])->toContain(' 400w, ')->toContain(' 800w, ')->toEndWith(' 1600w')
        ->and($responsive['src'])->toContain('/media/variants/photo/')
        ->and($responsive['position'])->toBe('30% 20%')
        ->and($responsive)->toMatchArray(['width' => 1600, 'height' => 900, 'alt' => null]);
});

it('makes a new crop file when the focal point moves', function () {
    $image = media()->upload(UploadedFile::fake()->image('photo.jpg', 800, 400))->fresh();
    $before = $image->variants['thumbnail']['path'];

    $image->update(['focal_x' => 0, 'focal_y' => 50]);
    GenerateMediaVariantsJob::dispatchSync($image, ['thumbnail' => config('y-site-kit.media.variants.thumbnail') ?? ImagePreset::THUMBNAIL]);

    expect($image->fresh()->variants['thumbnail']['path'])->not->toBe($before)
        ->and($image->fresh()->variants)->toHaveKey('large');
});

it('takes the variants from the config', function () {
    config(['y-site-kit.media.variants' => ['card' => ['width' => 300, 'height' => 200, 'fit' => true, 'quality' => 80]]]);

    $image = media()->upload(UploadedFile::fake()->image('photo.jpg', 900, 900))->fresh();

    expect(array_keys($image->variants))->toBe(['card'])
        ->and($image->variants['card'])->toMatchArray(['width' => 300, 'height' => 200]);
});

it('stores a PDF as it came', function () {
    $file = media()->upload(pdfUpload('Program kurzu.pdf'))->fresh();

    expect($file)
        ->path->toBe('media/files/program-kurzu.pdf')
        ->extension->toBe('pdf')
        ->status->toBe(MediaStatus::Completed)
        ->is_pdf->toBeTrue()
        ->sha256->toBe($file->original_sha256);
    Storage::disk('public')->assertExists($file->path);
});

it('streams a private file through the site route and a missing one as a reported 404', function () {
    Storage::fake('library');
    Route::get('/admin/media-files/{mediaFile}/file', fn () => '')->name('admin.media-files.file');
    app('router')->getRoutes()->refreshNameLookups();
    $file = media()->onDisk('library')->upload(pdfUpload());

    expect($file->disk)->toBe('library')
        ->and($file->url)->toEndWith('/admin/media-files/'.$file->id.'/file')
        ->and($file->inlineResponse()->getStatusCode())->toBe(200);

    Storage::disk('library')->delete($file->path);
    $reported = [];
    app(ExceptionHandler::class)->reportable(function (MissingMediaFile $e) use (&$reported) {
        $reported[] = $e->getMessage();
    });

    expect(fn () => $file->downloadResponse())->toThrow(HttpException::class);
    expect($reported[0] ?? '')->toContain("disk 'library'");
});

it('replaces an image in place and removes its old files', function () {
    $image = media()->upload(UploadedFile::fake()->image('old.jpg', 600, 600))->fresh();
    $old = [$image->path, ...collect($image->variants)->pluck('path')];
    $image->update(['focal_x' => 10, 'focal_y' => 10]);

    $new = media()->replace($image, UploadedFile::fake()->image('new.jpg', 500, 400))->fresh();

    expect($new->id)->toBe($image->id)
        ->and($new->path)->toBe('media/images/new.webp')
        ->and($new->width)->toBe(500)
        ->and($new->focal_x)->toBeNull()
        ->and($new->status)->toBe(MediaStatus::Completed)
        ->and($new->variants)->toHaveKey('thumbnail');
    foreach ($old as $path) {
        Storage::disk('public')->assertMissing($path);
    }
});

it('replaces a PDF in place', function () {
    $file = media()->upload(pdfUpload('v1.pdf'));

    $new = media()->replaceFile($file, pdfUpload('v2.pdf'))->fresh();

    expect($new->id)->toBe($file->id)->and($new->path)->toBe('media/files/v2.pdf');
    Storage::disk('public')->assertMissing('media/files/v1.pdf');
});

it('deletes the row with its files', function () {
    $image = media()->upload(UploadedFile::fake()->image('photo.jpg', 400, 400))->fresh();
    $paths = [$image->path, ...collect($image->variants)->pluck('path')];

    media()->delete($image);

    expect(MediaFile::count())->toBe(0);
    foreach ($paths as $path) {
        Storage::disk('public')->assertMissing($path);
    }
});

it('attaches an upload to its record and detaches it without deleting', function () {
    $owner = TestMediaOwner::create(['name' => 'Ján']);

    $file = media()->upload(pdfUpload(), mediable: $owner);

    expect($owner->media()->pluck('id')->all())->toBe([$file->id]);

    media()->detach($file);

    expect($owner->media()->count())->toBe(0)->and(MediaFile::count())->toBe(1);
});

it('finds stuck images and makes their variants now', function () {
    $stored = media()->upload(UploadedFile::fake()->image('photo.jpg', 300, 300));
    // As if no worker ran it: queued 10 minutes ago, never made.
    DB::table('media_files')->where('id', $stored->id)->update(['status' => 'processing', 'variants' => null, 'updated_at' => now()->subMinutes(10)]);
    imageRow(['status' => MediaStatus::Processing]);
    imageRow(['status' => MediaStatus::Failed, 'path' => 'media/images/gone.webp', 'filename' => 'gone.webp']);

    expect(MediaFile::stuck()->count())->toBe(2)
        ->and($stored->fresh()->isStuck())->toBeTrue();

    $failed = media()->reprocess(MediaFile::stuck()->get());

    expect($failed)->toHaveCount(1)
        ->and($failed->first()->filename)->toBe('gone.webp')
        ->and($stored->fresh()->status)->toBe(MediaStatus::Completed);
});

it('lists files nothing uses and where the others are used', function () {
    config(['y-site-kit.media.usage' => [TestMediaUsage::class]]);
    $used = imageRow();
    $inText = imageRow();
    $unused = imageRow();
    TestMediaOwner::create(['name' => 'Ako začať', 'media_file_id' => $used->id]);
    TestMediaUsage::$inText = [$inText->id];

    expect(MediaFile::unused()->pluck('id')->all())->toBe([$unused->id])
        ->and(app(MediaUsage::class)->for($used))->toBe(['Článok: Ako začať'])
        ->and(MediaUsage::label('Článok', null))->toBe('Článok: (bez názvu)');

    TestMediaUsage::$inText = [];
});

it('queues the sharing picture once an hour, the image until it exists', function () {
    Queue::fake();
    $image = imageRow();

    expect($image->shareImageUrl())->toBe($image->url);
    $image->shareImageUrl();

    Queue::assertPushed(GenerateMediaVariantsJob::class, 1);
    Queue::assertPushed(GenerateMediaVariantsJob::class, fn ($job) => array_keys($job->variants) === ['share'] && $job->extension === 'jpg' && $job->queue === 'media');
});

it('backfills only the sizes an image is missing', function () {
    Queue::fake();
    $variant = ['path' => 'media/variants/a/x.webp', 'width' => 1];
    $old = imageRow(['variants' => ['thumbnail' => $variant, 'medium' => $variant, 'large' => $variant, 'preview' => $variant]]);
    imageRow(['variants' => ['thumbnail' => $variant, 'small' => $variant, 'medium' => $variant, 'large' => $variant, 'preview' => $variant]]);

    $this->artisan('media:backfill-variants', ['--dry-run' => true])->assertSuccessful();
    Queue::assertNothingPushed();

    $this->artisan('media:backfill-variants', ['--queue' => true])->assertSuccessful();
    Queue::assertPushed(GenerateMediaVariantsJob::class, 1);
    Queue::assertPushed(GenerateMediaVariantsJob::class, fn ($job) => $job->media->is($old) && array_keys($job->variants) === ['small']);
});

it('deletes only old files no row points to', function () {
    Storage::fake('library');
    $image = media()->upload(UploadedFile::fake()->image('kept.jpg', 300, 300))->fresh();
    $private = media()->onDisk('library')->upload(pdfUpload('private.pdf'));
    Storage::disk('public')->put('media/images/orphan.webp', 'x');
    Storage::disk('public')->put('media/variants/kept/old-crop.webp', 'x');
    Storage::disk('library')->put('media/files/lost.pdf', 'x');
    Storage::disk('public')->put('sitemaps/sitemap.xml', 'x');
    $old = now()->subDays(2)->getTimestamp();
    foreach (['public' => [$image->path, $image->variants['thumbnail']['path'], 'media/images/orphan.webp', 'media/variants/kept/old-crop.webp', 'sitemaps/sitemap.xml'], 'library' => [$private->path, 'media/files/lost.pdf']] as $disk => $paths) {
        foreach ($paths as $path) {
            touch(Storage::disk($disk)->path($path), $old);
        }
    }
    // Still being uploaded - no row yet.
    Storage::disk('public')->put('media/files/uploading.pdf', 'x');

    expect(collect(PruneMediaOrphans::find())->map(fn ($orphan) => implode(':', $orphan))->sort()->values()->all())->toBe([
        'library:media/files/lost.pdf',
        'public:media/images/orphan.webp',
        'public:media/variants/kept/old-crop.webp',
    ]);

    $this->artisan('media:prune-orphans', ['--dry-run' => true])->assertSuccessful();
    Storage::disk('public')->assertExists('media/images/orphan.webp');

    $this->artisan('media:prune-orphans')->assertSuccessful();

    Storage::disk('public')->assertMissing('media/images/orphan.webp');
    Storage::disk('library')->assertMissing('media/files/lost.pdf');
    Storage::disk('public')->assertExists($image->path);
    Storage::disk('public')->assertExists($image->variants['thumbnail']['path']);
    Storage::disk('library')->assertExists($private->path);
    Storage::disk('public')->assertExists('media/files/uploading.pdf');
    Storage::disk('public')->assertExists('sitemaps/sitemap.xml');
});

it('runs the commands only with the module on', function () {
    config(['y-site-kit.modules' => []]);

    $this->artisan('media:backfill-variants')->assertFailed();
    $this->artisan('media:prune-orphans')->assertFailed();
});

it('limits the size, videos more', function () {
    config(['y-site-kit.media.max_kb' => 100, 'y-site-kit.media.max_video_kb' => 300]);
    $check = fn (UploadedFile $file) => Validator::make(['file' => $file], ['file' => [new MediaUploadSize]]);

    expect($check(UploadedFile::fake()->create('a.jpg', 99, 'image/jpeg'))->passes())->toBeTrue()
        ->and($check(UploadedFile::fake()->create('v.mp4', 200, 'video/mp4'))->passes())->toBeTrue()
        ->and($check(UploadedFile::fake()->create('v.mp4', 301, 'video/mp4'))->passes())->toBeFalse()
        ->and($check(UploadedFile::fake()->create('a.jpg', 101, 'image/jpeg'))->errors()->first('file'))
        ->toBe('Súbor file je príliš veľký - obrázky a PDF môžu mať najviac 0 MB, videá 0 MB.');
});

it('takes images, PDFs, videos and captions by their content', function () {
    // Real files: a fake's type comes from its name, not its content.
    $file = function (string $name, string $content): UploadedFile {
        $path = tempnam(sys_get_temp_dir(), 'media');
        file_put_contents($path, $content);

        return new UploadedFile($path, $name, null, null, true);
    };
    $check = fn (UploadedFile $file) => Validator::make(['file' => $file], ['file' => [new MediaUploadType]])->passes();
    $png = UploadedFile::fake()->image('a.png')->getContent();

    expect($check($file('a.png', $png)))->toBeTrue()
        ->and($check($file('fotka.pdf', $png)))->toBeTrue()
        ->and($check($file('program.pdf', "%PDF-1.4\n1 0 obj << >> endobj\ntrailer << >>\n%%EOF")))->toBeTrue()
        ->and($check($file('titulky.vtt', "WEBVTT\n\n00:00.000 --> 00:01.000\nAhoj")))->toBeTrue()
        ->and($check($file('titulky.txt', "WEBVTT\n\n00:00.000 --> 00:01.000\nAhoj")))->toBeFalse()
        ->and($check($file('skript.pdf', '<?php echo 1;')))->toBeFalse();
});

it('reads PHP\'s upload limits', function () {
    expect(UploadLimit::bytes('8M'))->toBe(8388608)
        ->and(UploadLimit::bytes('512K'))->toBe(524288)
        ->and(UploadLimit::bytes('1G'))->toBe(1073741824)
        ->and(UploadLimit::bytes('-1'))->toBe(0)
        ->and(UploadLimit::fileMaxLabel())->toMatch('/^(\d+(,\d)? MB|bez limitu)$/');
});

it('sends a too large form back with the message under its fields', function () {
    $notified = [];
    HandleTooLargeUploads::notifyUsing(function (string $message) use (&$notified) {
        $notified[] = $message;
    });
    // As the sites do: Laravel's ValidatePostSize out, the kit's in the web group.
    $kernel = app(Kernel::class);
    $kernel->setGlobalMiddleware(array_values(array_diff($kernel->getGlobalMiddleware(), [ValidatePostSize::class])));
    Route::post('/upload', fn () => 'ok')->middleware(['web', HandleTooLargeUploads::class]);

    $this->from('/form')
        ->call('POST', '/upload', [], [], [], ['CONTENT_LENGTH' => UploadLimit::postMaxBytes() + 1])
        ->assertRedirect('/form')
        ->assertSessionHasErrors(['photo' => HandleTooLargeUploads::message()]);

    expect($notified)->toBe([HandleTooLargeUploads::message()])
        ->and(HandleTooLargeUploads::message())->toStartWith('Súbor je príliš veľký - naraz sa dá nahrať najviac ');

    HandleTooLargeUploads::notifyUsing(null);
})->skip(fn () => UploadLimit::postMaxBytes() === 0, 'post_max_size has no limit here');

it('uses the site\'s model', function () {
    config(['y-site-kit.media.model' => TestSiteMediaFile::class]);

    expect(Media::model())->toBe(TestSiteMediaFile::class)
        ->and(media()->upload(pdfUpload()))->toBeInstanceOf(TestSiteMediaFile::class);
});

class TestSiteMediaFile extends MediaFile {}

it('makes no default variants of an image narrower than the setting, its other ones still', function () {
    config(['y-site-kit.media.variants_min_width' => 201]);

    $icon = media()->upload(UploadedFile::fake()->image('icon.jpg', 56, 56))->fresh();
    $edge = media()->upload(UploadedFile::fake()->image('edge.jpg', 201, 201))->fresh();

    expect($icon->variants)->toBeEmpty()
        ->and($icon->status)->toBe(MediaStatus::Completed)
        ->and(array_keys($edge->variants))->toBe(['thumbnail', 'small', 'medium', 'large', 'preview']);

    GenerateMediaVariantsJob::dispatchSync($icon, ['thumbnail' => ImagePreset::THUMBNAIL, 'card' => ['width' => 40, 'quality' => 80]]);

    expect(array_keys($icon->fresh()->variants))->toBe(['card']);
});

it('backfills no default variants of an image narrower than the setting', function () {
    Queue::fake();
    config(['y-site-kit.media.variants_min_width' => 201]);
    imageRow(['width' => 56]);
    $photo = imageRow(['width' => 800]);
    $unknown = imageRow();

    $this->artisan('media:backfill-variants', ['--queue' => true])->assertSuccessful();

    Queue::assertPushed(GenerateMediaVariantsJob::class, 2);
    Queue::assertPushed(GenerateMediaVariantsJob::class, fn ($job) => $job->media->is($photo));
    Queue::assertPushed(GenerateMediaVariantsJob::class, fn ($job) => $job->media->is($unknown));
});

it('versions the srcset addresses and leaves out an original wider than the large size', function () {
    $image = imageRow(['width' => 4000, 'variants' => [
        'small' => ['path' => 'media/variants/a/small.webp', 'width' => 400],
        'medium' => ['path' => 'media/variants/a/medium.webp', 'width' => 800],
        'large' => ['path' => 'media/variants/a/large.webp', 'width' => 1600],
    ]]);
    $v = '?v='.$image->updated_at->getTimestamp();

    $responsive = $image->responsiveImage();

    expect($responsive['src'])->toEndWith("large.webp{$v}")
        ->and($responsive['srcset'])->toContain("small.webp{$v} 400w, ")->toContain("medium.webp{$v} 800w, ")->toEndWith("large.webp{$v} 1600w")
        ->and($responsive['srcset'])->not->toContain('4000w');
});

it('keeps a small upload\'s original in its srcset, and gives no srcset without variants', function () {
    $image = imageRow(['width' => 1200, 'variants' => ['medium' => ['path' => 'media/variants/a/medium.webp', 'width' => 800]]]);

    expect($image->responsiveImage())
        ->src->toBe($image->url)
        ->srcset->toContain('medium.webp?v=')->toContain(' 800w, ')->toEndWith("{$image->url} 1200w")
        ->width->toBe(1200);

    expect(imageRow(['width' => 600])->responsiveImage())
        ->src->not->toBeNull()
        ->srcset->toBeNull()
        ->position->toBeNull();
});

it('gives no object-position with only one focal coordinate', function () {
    expect(imageRow(['focal_x' => 30])->objectPosition())->toBeNull()
        ->and(imageRow(['focal_y' => 20])->objectPosition())->toBeNull();
});

it('gives the sharing picture once it exists', function () {
    Queue::fake();
    $image = imageRow(['variants' => ['share' => ['path' => 'media/variants/a/share.jpg', 'width' => 1200]]]);

    expect($image->shareImageUrl())->toBe($image->publicUrl('media/variants/a/share.jpg'));
    Queue::assertNothingPushed();
});

it('makes the sharing picture as a 1200 x 630 JPEG and keeps the other variants', function () {
    $image = media()->upload(UploadedFile::fake()->image('photo.jpg', 2400, 1600))->fresh();
    $before = array_keys($image->variants);

    GenerateMediaVariantsJob::dispatchSync($image, ['share' => ImagePreset::SHARE], 'jpg');

    $variants = $image->fresh()->variants;

    expect(array_keys($variants))->toContain('share', ...$before)
        ->and($variants['share']['path'])->toEndWith('.jpg')
        ->and(getimagesizefromstring(Storage::disk('public')->get($variants['share']['path'])))->toMatchArray([0 => 1200, 1 => 630, 'mime' => 'image/jpeg']);
});

it('keeps the sharing picture apart from the other sizes in the queue', function () {
    $image = imageRow();

    expect((new GenerateMediaVariantsJob($image, ImagePreset::defaults()))->uniqueId())
        ->not->toBe((new GenerateMediaVariantsJob($image, ['share' => ImagePreset::SHARE], 'jpg'))->uniqueId());
});

it('lists stored AVIF copies first in the picture sources, without the server writing AVIF', function () {
    $image = imageRow(['variants' => [
        'small' => ['path' => 'media/variants/a/small.webp', 'width' => 400, 'avif' => ['path' => 'media/variants/a/small.avif']],
        'medium' => ['path' => 'media/variants/a/medium.webp', 'width' => 800, 'avif' => ['path' => 'media/variants/a/medium.avif']],
    ]]);

    $sources = $image->pictureSources();

    expect(array_column($sources, 'type'))->toBe(['image/avif', 'image/webp'])
        ->and($sources[0]['srcset'])->toContain('small.avif')->toContain(' 400w, ')->toContain('medium.avif')
        ->and($image->responsiveImage()['sources'])->toBe($sources)
        ->and($image->responsiveImage()['srcset'])->not->toContain('.avif')
        ->and(array_column(imageRow(['variants' => ['small' => ['path' => 'media/variants/b/small.webp', 'width' => 400]]])->pictureSources(), 'type'))->toBe(['image/webp']);
});

it('calls an image stuck only once the time limit has passed', function () {
    $image = imageRow(['status' => MediaStatus::Processing]);

    $this->travel(MediaFile::STUCK_AFTER_MINUTES - 1)->minutes();
    expect($image->fresh()->isStuck())->toBeFalse()
        ->and(MediaFile::stuck()->count())->toBe(0);

    $this->travel(2)->minutes();
    expect($image->fresh()->isStuck())->toBeTrue()
        ->and(MediaFile::stuck()->count())->toBe(1);
});
