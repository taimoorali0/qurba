<?php

use App\Models\ContentEntry;
use App\Models\ContentSource;
use Illuminate\Support\Facades\Http;

function fakeSunnah(): void
{
    config(['services.sunnah.key' => 'test-key']);
    Http::fake([
        'api.sunnah.com/v1/collections/bukhari/books?*' => Http::response(['data' => [['bookNumber' => '1']], 'next' => null]),
        'api.sunnah.com/v1/collections/bukhari/books/1/hadiths*' => Http::response(['data' => [[
            'collection' => 'bukhari', 'hadithNumber' => '1', 'hadith' => [
                ['lang' => 'en', 'chapterTitle' => 'Revelation', 'body' => '<p>Actions are <b>by intentions</b>.</p>',
                    'grades' => [['graded_by' => null, 'grade' => 'Sahih']]],
                ['lang' => 'ar', 'chapterTitle' => 'الوحي', 'body' => '<p>إنما الأعمال بالنيات</p>', 'grades' => []],
            ]]], 'next' => null]),
        'api.sunnah.com/v1/collections/bukhari' => Http::response(['name' => 'bukhari',
            'collection' => [['lang' => 'en', 'title' => 'Sahih al-Bukhari']]]),
    ]);
}

it('stages hadith as drafts under an unapproved source and sends the key as a header', function () {
    fakeSunnah();
    $this->artisan('qurba:import-sunnah', ['collection' => 'bukhari'])->assertSuccessful();

    $entry = ContentEntry::where('slug', 'bukhari-1')->firstOrFail();
    expect($entry->module)->toBe('hadith')
        ->and($entry->status)->toBe('draft')
        ->and($entry->body['en'])->toBe('Actions are by intentions.')
        ->and($entry->body['ar'])->toBe('إنما الأعمال بالنيات')
        ->and($entry->grading)->toBe('Sahih')
        ->and($entry->source->status)->toBe('pending_review')
        ->and($entry->source->redistribution_allowed)->toBeFalse();
    Http::assertSent(fn ($r) => $r->hasHeader('X-API-Key', 'test-key'));
    $this->getJson('/api/v1/library/hadith/bukhari-1')->assertNotFound();
});

it('does not overwrite published entries and writes nothing on dry run', function () {
    fakeSunnah();
    $this->artisan('qurba:import-sunnah', ['collection' => 'bukhari', '--dry-run' => true])->assertSuccessful();
    expect(ContentEntry::count())->toBe(0);

    $this->artisan('qurba:import-sunnah', ['collection' => 'bukhari'])->assertSuccessful();
    ContentEntry::where('slug', 'bukhari-1')->update(['status' => 'published', 'body' => json_encode(['en' => 'Reviewed'])]);
    $this->artisan('qurba:import-sunnah', ['collection' => 'bukhari'])->assertSuccessful();
    expect(ContentEntry::firstWhere('slug', 'bukhari-1')->body['en'])->toBe('Reviewed')
        ->and(ContentSource::count())->toBe(1);
});

it('fails without a key', function () {
    config(['services.sunnah.key' => null]);
    $this->artisan('qurba:import-sunnah', ['collection' => 'bukhari'])->assertFailed();
});
