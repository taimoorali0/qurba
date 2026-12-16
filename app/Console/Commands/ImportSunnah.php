<?php
namespace App\Console\Commands;

use App\Models\ContentAuditLog;
use App\Models\ContentEntry;
use App\Models\ContentSource;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/**
 * Stages hadith from the Sunnah.com API (refresh at least monthly, per their terms) as draft library entries for admin review.
 * Nothing is published: the source starts pending_review without redistribution permission.
 */
class ImportSunnah extends Command
{
    protected $signature = 'qurba:import-sunnah {collection : Sunnah.com collection, e.g. bukhari, muslim, riyadussalihin}
        {--limit=0 : Stop after this many hadith (0 = whole collection)} {--dry-run}';
    protected $description = 'Stage Sunnah.com hadith as draft library entries for review';

    public function handle(): int
    {
        $key = config('services.sunnah.key');
        if (! $key) { $this->error('SUNNAH_API_KEY is not set.'); return self::FAILURE; }
        $collection = strtolower($this->argument('collection'));
        if (! preg_match('/^[a-z0-9]+$/', $collection)) { $this->error('Invalid collection name.'); return self::FAILURE; }
        $max = max(0, (int) $this->option('limit'));
        $http = Http::baseUrl(rtrim(config('services.sunnah.url'), '/'))
            ->withHeaders(['X-API-Key' => $key])->acceptJson()->timeout(30)->retry(3, 1000, throw: false);

        $meta = $http->get("/collections/{$collection}");
        if (! $meta->successful()) {
            $this->error("Sunnah.com returned HTTP {$meta->status()} for collection {$collection}.");
            return self::FAILURE;
        }
        $title = collect($meta->json('collection', []))->firstWhere('lang', 'en')['title'] ?? $meta->json('title') ?? $collection;

        $rows = [];
        $get = function (string $path, array $query) use ($http) {
            usleep(300_000); // Sunnah.com plan: max 5 requests/second, 5,000/day
            $res = $http->get($path, $query);
            if (! $res->successful()) throw new \RuntimeException("Sunnah.com returned HTTP {$res->status()} for {$path}.");
            return $res;
        };
        try {
            $books = [];
            for ($page = 1; $page; $page = $res->json('next')) {
                $res = $get("/collections/{$collection}/books", ['limit' => 100, 'page' => $page]);
                foreach ($res->json('data', []) as $b) $books[] = (string) $b['bookNumber'];
            }
            foreach ($books as $book) {
                for ($page = 1; $page; $page = $res->json('next')) {
                    $res = $get("/collections/{$collection}/books/".rawurlencode($book).'/hadiths', ['limit' => 100, 'page' => $page]);
                    foreach ($res->json('data', []) as $h) {
                        if ($row = $this->map($collection, $title, $h)) $rows[] = $row;
                        if ($max && count($rows) >= $max) break 3;
                    }
                }
            }
        } catch (\RuntimeException $e) {
            $this->error($e->getMessage());
            return self::FAILURE;
        }
        $this->line(count($rows)." hadith fetched from {$title}.");
        if ($this->option('dry-run') || ! $rows) return self::SUCCESS;

        $created = 0;
        DB::transaction(function () use ($rows, $collection, $title, &$created) {
            $source = ContentSource::firstOrCreate(['type' => 'other', 'name' => "Sunnah.com — {$title}", 'edition' => $collection], [
                'source_url' => "https://sunnah.com/{$collection}", 'attribution' => 'Sunnah.com',
                'license' => 'Sunnah.com API terms; redistribution permission must be confirmed', 'status' => 'pending_review',
            ]);
            foreach ($rows as $i => $row) {
                $entry = ContentEntry::firstOrNew(['module' => 'hadith', 'slug' => $row['slug']]);
                if ($entry->exists && $entry->status === 'published') continue; // never overwrite reviewed content
                $created += $entry->exists ? 0 : 1;
                $entry->fill($row + ['content_source_id' => $source->id, 'sort' => $i, 'status' => 'draft'])->save();
            }
            ContentAuditLog::record($source, 'imported', null, ['provider' => 'sunnah.com', 'collection' => $collection, 'count' => count($rows)]);
        });
        $this->info("{$created} new, ".(count($rows) - $created).' updated or skipped. Entries are drafts until reviewed in the admin.');
        return self::SUCCESS;
    }

    private function map(string $collection, string $title, array $h): ?array
    {
        $number = trim((string) ($h['hadithNumber'] ?? ''));
        if ($number === '') return null;
        $byLang = collect($h['hadith'] ?? [])->keyBy('lang');
        $body = $byLang->map(fn ($t) => $this->clean($t['body'] ?? ''))->filter()->all();
        if (! $body) return null;
        $grade = collect($byLang['en']['grades'] ?? $byLang['ar']['grades'] ?? [])->first();
        $chapter = $this->clean($byLang['en']['chapterTitle'] ?? $byLang['ar']['chapterTitle'] ?? '');
        return [
            'slug' => $collection.'-'.preg_replace('/[^a-z0-9]+/', '-', strtolower($number)),
            'collection' => $title,
            'chapter' => $chapter !== '' ? mb_substr($chapter, 0, 255) : null,
            'reference' => "{$title} {$number}",
            'grading' => $grade ? mb_substr(trim(($grade['grade'] ?? '').(isset($grade['graded_by']) ? ' ('.$grade['graded_by'].')' : '')), 0, 255) : null,
            'title' => ['en' => "{$title} {$number}"],
            'body' => $body,
        ];
    }

    private function clean(string $html): string
    {
        $text = html_entity_decode(strip_tags(preg_replace('/<br\s*\/?>/i', "\n", $html)), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        return trim(preg_replace("/[ \t]+/", ' ', $text));
    }
}
