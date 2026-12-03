<?php

namespace ErnestDefoe\Phrasebook\Tests\integration\api;

use ErnestDefoe\Phrasebook\Net\Http;
use ErnestDefoe\Phrasebook\Settings\Settings;
use ErnestDefoe\Phrasebook\Tests\unit\FakeHttp;
use Flarum\Testing\integration\RetrievesAuthorizedUsers;
use Flarum\Testing\integration\TestCase;
use Flarum\User\User;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Psr\Http\Message\ResponseInterface;

class PhrasebookTest extends TestCase
{
    use RetrievesAuthorizedUsers;

    private FakeHttp $http;

    protected function setUp(): void
    {
        parent::setUp();

        $this->extension('fof-linguist', 'ernestdefoe-phrasebook');

        $this->prepareDatabase([
            User::class => [$this->normalUser()],
        ]);

        $this->setting(Settings::PREFIX.'provider', 'openai');
        $this->setting(Settings::PREFIX.'models', '{"openai":"gpt-test"}');
        $this->setting(Settings::PREFIX.'prices', '{"openai|gpt-test":{"in":1,"out":2}}');
        $this->setting(Settings::PREFIX.'batch_size', '100');

        $this->http = new FakeHttp();
    }

    /**
     * Starting and pushing do their work once per language: separate writes
     * by design, capped at 20 languages a start (and 50 runs a push), not one
     * per record. Eight languages must not read as an N+1.
     */
    protected function repeatedQueryThreshold(): int
    {
        return 20;
    }

    private function call(string $method, string $path, ?int $actor = 1, array $body = [], array $query = []): ResponseInterface
    {
        $options = $actor ? ['authenticatedAs' => $actor] : [];
        if ($body) {
            $options['json'] = $body;
        }

        $request = $this->request($method, '/api/phrasebook'.$path, $options);

        if ($query) {
            $request = $request->withQueryParams($query);
        }

        $this->app()->getContainer()->instance(Http::class, $this->http);

        return $this->send($request);
    }

    /**
     * @return array<mixed>
     */
    private function json(ResponseInterface $response): array
    {
        return json_decode((string) $response->getBody(), true) ?? [];
    }

    /** A model that translates every string as "XX: " + the English. */
    private function answerBatches(): void
    {
        $this->http = new class extends FakeHttp {
            protected function send(string $method, array $target, array $headers, ?string $body, int $timeout): \ErnestDefoe\Phrasebook\Net\Response
            {
                $this->sent[] = ['method' => $method, 'target' => $target, 'headers' => $headers, 'body' => $body === null ? null : json_decode($body, true)];
                $items = json_decode(json_decode((string) $body, true)['messages'][1]['content'], true);
                $out = array_map(fn ($item) => ['id' => $item['id'], 'text' => 'XX: '.$item['text']], $items);

                return new \ErnestDefoe\Phrasebook\Net\Response(200, [], (string) json_encode([
                    'choices' => [['finish_reason' => 'stop', 'message' => ['content' => json_encode(['translations' => $out])]]],
                    'usage' => ['prompt_tokens' => 1000, 'completion_tokens' => 500],
                ]));
            }
        };
    }

    /**
     * Steps a run until it stops working.
     *
     * @return array<mixed>
     */
    private function finish(int $id): array
    {
        for ($i = 0; $i < 100; $i++) {
            $run = $this->json($this->call('POST', "/runs/$id/step"));
            if (! in_array($run['run']['status'], ['queued', 'running'], true)) {
                return $run;
            }
        }

        return $run;
    }

    /** @return list<array{0: string, 1: string, 2?: array<string, mixed>}> */
    public static function routes(): array
    {
        return [
            ['GET', ''],
            ['POST', '/keys/openai', ['key' => 'sk-x']],
            ['DELETE', '/keys/openai'],
            ['GET', '/models/openai'],
            ['POST', '/test/openai', ['model' => 'gpt-test']],
            ['GET', '/scan'],
            ['POST', '/runs', ['locales' => ['de'], 'reasons' => ['missing'], 'provider' => 'openai', 'model' => 'gpt-test', 'budget' => 1]],
            ['GET', '/runs/1'],
            ['POST', '/runs/1/step'],
            ['POST', '/runs/1/save'],
            ['POST', '/runs/push-all', ['ids' => [1]]],
            ['DELETE', '/runs/1'],
            ['GET', '/runs/1/items'],
            ['PATCH', '/runs/1/items/1', ['status' => 'accepted']],
            ['POST', '/export', ['locale' => 'de']],
        ];
    }

    /**
     * @param array<string, mixed> $body
     */
    #[Test]
    #[DataProvider('routes')]
    public function every_route_is_for_administrators_only(string $method, string $path, array $body = []): void
    {
        // A guest's write is stopped by the CSRF check (400) before it gets that far.
        $this->assertContains($this->call($method, $path, null, $body)->getStatusCode(), $method === 'GET' ? [401, 403] : [400, 401, 403], "guest $method $path");
        $this->assertSame(403, $this->call($method, $path, 2, $body)->getStatusCode(), "member $method $path");
        $this->assertSame([], $this->http->sent, 'nothing was sent anywhere');
    }

    #[Test]
    public function the_key_is_stored_encrypted_and_never_sent_back(): void
    {
        $saved = $this->call('POST', '/keys/openai', 1, ['key' => 'sk-proj-SECRETSECRETSECRET1234']); // gitleaks:allow (a made-up test key)
        $this->assertSame(200, $saved->getStatusCode());
        $this->assertSame('…1234', $this->json($saved)['keyHint']);

        $row = $this->database()->table('phrasebook_keys')->where('provider', 'openai')->first();
        $this->assertStringNotContainsString('SECRET', $row->secret);

        $state = (string) $this->call('GET', '')->getBody();
        $this->assertStringNotContainsString('SECRET', $state);
        $this->assertStringContainsString('"hasKey":true', $state);

        // Not in the forum's settings either (they all go to the admin page).
        $this->assertStringNotContainsString('SECRET', (string) json_encode($this->database()->table('settings')->get()));

        // And it is what the provider receives.
        $this->answerBatches();
        $this->call('POST', '/test/openai', 1, ['model' => 'gpt-test', 'locale' => 'de']);
        $this->assertSame('Bearer sk-proj-SECRETSECRETSECRET1234', $this->http->sent[0]['headers']['Authorization']);
    }

    #[Test]
    public function a_run_translates_validates_and_saves_to_linguist(): void
    {
        $this->call('POST', '/keys/openai', 1, ['key' => 'sk-x']);
        $this->answerBatches();

        $estimate = $this->json($this->call('POST', '/runs', 1, ['dry' => true, 'locales' => ['nl'], 'namespaces' => ['core'], 'reasons' => ['missing'], 'provider' => 'openai', 'model' => 'gpt-test', 'budget' => 5]));
        $strings = $estimate['locales']['nl']['strings'];
        $this->assertGreaterThan(10, $strings);
        $this->assertGreaterThan(0, $estimate['locales']['nl']['high']);
        $this->assertSame([], $this->http->sent, 'a dry run calls nobody');

        $started = $this->call('POST', '/runs', 1, ['locales' => ['nl'], 'namespaces' => ['core'], 'reasons' => ['missing'], 'provider' => 'openai', 'model' => 'gpt-test', 'budget' => 5, 'tone' => 'formal', 'glossary' => 'tag = label']);
        $this->assertSame(200, $started->getStatusCode(), (string) $started->getBody());
        $id = $this->json($started)['runs'][0]['id'];

        $run = $this->finish($id);

        $this->assertSame('review', $run['run']['status']);
        // The fake model copies the English, so a plural that gives only
        // "other" is refused: Dutch needs "one" as well.
        $failed = $this->database()->table('phrasebook_items')->where('run_id', $id)->where('status', 'failed')->pluck('errors')->all();
        foreach ($failed as $errors) {
            $this->assertStringContainsString('plural_form_missing', (string) $errors);
        }
        $this->assertSame($strings, $run['counts']['translated'] + count($failed));
        $strings = $run['counts']['translated'];
        $this->assertEqualsWithDelta(count($this->http->sent) * 0.002, $run['run']['spent'], 1e-6);
        $this->assertStringContainsString('formally', $this->http->sent[0]['body']['messages'][0]['content']);
        $this->assertStringContainsString('tag => label', $this->http->sent[0]['body']['messages'][0]['content']);

        $this->assertSame($strings, $this->json($this->call('POST', "/runs/$id/accept-all"))['accepted']);
        $saved = $this->json($this->call('POST', "/runs/$id/save"));
        $this->assertSame($strings, $saved['saved']);
        $this->assertSame($strings, $this->database()->table('fof_linguist_strings')->where('locale', 'nl')->count());

        // Saved strings no longer count as missing.
        $scan = $this->json($this->call('GET', '/scan', 1, [], ['locale' => 'nl']));
        $linguist = array_values(array_filter($scan['groups'], fn ($g) => $g['namespace'] === 'core'))[0];
        $this->assertSame(count($failed), $linguist['missing']);

        // And the export carries them.
        $export = $this->call('POST', '/export', 1, ['locale' => 'nl', 'format' => 'yaml']);
        $this->assertSame(200, $export->getStatusCode());
        $this->assertStringContainsString('XX: ', (string) $export->getBody());
        $this->assertStringContainsString('attachment;', $export->getHeaderLine('Content-Disposition'));
    }

    #[Test]
    public function an_extension_with_nothing_left_to_translate_is_still_listed(): void
    {
        $english = $this->app()->getContainer()->make(\ErnestDefoe\Phrasebook\Strings\Scanner::class)->english();
        $rows = [];
        foreach ($english as $key => $source) {
            if (str_starts_with($key, 'validation.')) {
                $rows[] = ['key' => $key, 'value' => $source.' (nl)', 'locale' => 'nl'];
            }
        }
        $this->assertNotEmpty($rows);
        $this->database()->table('fof_linguist_strings')->insert($rows);

        $groups = array_column($this->json($this->call('GET', '/scan', 1, [], ['locale' => 'nl']))['groups'], null, 'namespace');

        // The admin shows it as up to date, so a fully translated extension
        // doesn't vanish from the list.
        $this->assertArrayHasKey('validation', $groups);
        $this->assertSame(0, $groups['validation']['missing'] + $groups['validation']['stale'] + $groups['validation']['identical']);
        $this->assertSame(count($rows), $groups['validation']['total']);
    }

    #[Test]
    public function each_language_translates_only_the_extensions_ticked_under_it(): void
    {
        $this->call('POST', '/keys/openai', 1, ['key' => 'sk-x']);
        $base = ['dry' => true, 'reasons' => ['missing'], 'provider' => 'openai', 'model' => 'gpt-test', 'budget' => 5];
        $count = fn (string $locale, array $namespaces) => $this->json($this->call('POST', '/runs', 1, $base + ['locales' => [$locale], 'namespaces' => $namespaces]))['locales'][$locale]['strings'];

        $core = $count('nl', ['core']);
        $validation = $count('fr', ['validation']);
        $this->assertGreaterThan(0, $core);
        $this->assertGreaterThan(0, $validation);

        // One request, each language with its own ticks; one with none ticked.
        $estimate = $this->json($this->call('POST', '/runs', 1, $base + [
            'locales' => ['nl', 'fr', 'de'],
            'namespaces' => ['nl' => ['core'], 'fr' => ['validation'], 'de' => []],
        ]));
        $this->assertSame($core, $estimate['locales']['nl']['strings']);
        $this->assertSame($validation, $estimate['locales']['fr']['strings']);
        $this->assertSame(0, $estimate['locales']['de']['strings']);

        // A language left out of the map gets everything, as a plain list always did.
        $all = $this->json($this->call('POST', '/runs', 1, $base + ['locales' => ['nl', 'fr'], 'namespaces' => ['nl' => ['core']]]));
        $this->assertGreaterThan($core, $all['locales']['fr']['strings']);

        // Starting skips the language with nothing ticked.
        $this->answerBatches();
        $started = $this->json($this->call('POST', '/runs', 1, ['dry' => false] + $base + [
            'locales' => ['nl', 'de'],
            'namespaces' => ['nl' => ['validation'], 'de' => []],
        ]));
        $this->assertSame(['nl'], array_column($started['runs'], 'locale'));
    }

    #[Test]
    public function keys_that_differ_only_in_case_start_and_never_overwrite_each_other_in_linguist(): void
    {
        // mrcaspan/flarum2-email-editor has placeholder_help.Attendee and
        // placeholder_help.attendee. MySQL compares text case-insensitively, so
        // the second key broke the run's unique index: Start translation 500ed.
        $locales = $this->app()->getContainer()->make(\Flarum\Locale\LocaleManager::class);
        $locales->addTranslations('en', __DIR__.'/../../fixtures/case-twins/en.yml');
        $locales->clearCache();
        $this->call('POST', '/keys/openai', 1, ['key' => 'sk-x']);
        $this->answerBatches();

        $started = $this->call('POST', '/runs', 1, ['locales' => ['nl'], 'namespaces' => ['casetwins'], 'reasons' => ['missing'], 'provider' => 'openai', 'model' => 'gpt-test', 'budget' => 5]);
        $this->assertSame(200, $started->getStatusCode(), (string) $started->getBody());
        $id = $this->json($started)['runs'][0]['id'];

        $this->assertSame(2, $this->finish($id)['counts']['translated']);
        $this->call('POST', "/runs/$id/accept-all");
        $saved = $this->json($this->call('POST', "/runs/$id/save"));

        // Linguist's own unique index is case-insensitive on MySQL, so there it
        // holds only one of the pair: the other is skipped, never written over it.
        $rows = $this->database()->table('fof_linguist_strings')->where('locale', 'nl')->where('key', 'like', 'casetwins.%')->pluck('value', 'key')->all();
        $this->assertSame(2, $saved['saved'] + $saved['skipped']);
        $this->assertCount($saved['saved'], $rows);
        foreach ($rows as $key => $value) {
            $this->assertSame('XX: '.substr($key, strlen('casetwins.admin.')), $value);
        }
    }

    #[Test]
    public function a_long_glossary_for_many_languages_still_starts_and_fits_the_settings_column(): void
    {
        // Each start remembers its tone, notes and glossary per language in one
        // setting; MySQL's settings.value is TEXT (64 KB), so eight languages with
        // a long glossary used to overflow it and the start failed with a 500.
        $this->call('POST', '/keys/openai', 1, ['key' => 'sk-x']);
        $this->answerBatches();
        $locales = ['de', 'es', 'pt', 'it', 'fr', 'nl', 'zh-Hans', 'pl'];
        $glossary = implode("\n", array_fill(0, 400, 'Diskussion = discussion'));

        $response = $this->call('POST', '/runs', 1, [
            'dry' => false, 'locales' => $locales, 'namespaces' => ['validation'], 'reasons' => ['missing'],
            'provider' => 'openai', 'model' => 'gpt-test', 'budget' => 5, 'glossary' => $glossary,
        ]);

        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $stored = (string) $this->app()->getContainer()->make(\Flarum\Settings\SettingsRepositoryInterface::class)->get(Settings::PREFIX.'style');
        $this->assertLessThanOrEqual(65535, strlen($stored));
        // The language started last is always remembered.
        $this->assertSame($glossary, json_decode($stored, true)['pl']['glossary']);
    }

    #[Test]
    public function accept_and_push_all_saves_every_finished_language_and_clears_it_from_the_list(): void
    {
        $this->call('POST', '/keys/openai', 1, ['key' => 'sk-x']);
        $this->answerBatches();
        $locales = ['nl', 'fr', 'de', 'es', 'it', 'ja', 'pl', 'sv'];

        $started = $this->json($this->call('POST', '/runs', 1, [
            'locales' => $locales, 'namespaces' => ['validation'], 'reasons' => ['missing'], 'provider' => 'openai', 'model' => 'gpt-test', 'budget' => 5,
        ]));
        $ids = array_column($started['runs'], 'id');
        $this->assertCount(8, $ids);

        foreach ($ids as $id) {
            $this->assertSame('review', $this->finish($id)['run']['status']);
        }

        // One string in one language failed; one more language is still at work.
        $items = $this->database()->table('phrasebook_items');
        $failedId = $items->clone()->where('run_id', $ids[2])->value('id');
        $items->clone()->where('id', $failedId)->update(['status' => 'failed', 'errors' => '[{"code":"argument_missing","detail":"attribute"}]']);
        $this->database()->table('phrasebook_runs')->where('id', $ids[7])->update(['status' => 'running']);
        $perRun = $items->clone()->where('run_id', $ids[0])->count();

        $results = $this->json($this->call('POST', '/runs/push-all', 1, ['ids' => $ids]))['results'];

        $this->assertCount(7, $results, 'a run still at work is left alone');
        foreach ($results as $result) {
            $failed = $result['id'] === $ids[2] ? 1 : 0;
            $this->assertSame($perRun - $failed, $result['accepted']);
            $this->assertSame($perRun - $failed, $result['saved']);
            $this->assertSame($failed, $result['failed']);
            $this->assertSame(! $failed, $result['cleared']);
            $this->assertSame($perRun - $failed, $this->database()->table('fof_linguist_strings')->where('locale', $result['locale'])->count());
        }

        // Shown on the forum without a cache clear: every frontend is marked to
        // rebuild its locale bundles, and Linguist no longer asks for a clear.
        $this->assertSame('1', $this->database()->table('settings')->where('key', 'assets_dirty.forum')->value('value'));
        $this->assertNull($this->database()->table('settings')->where('key', 'fof.linguist.should-clear-cache')->value('value'));

        // The list keeps the language with a failure (and why) and the one at work.
        $runs = $this->json($this->call('GET', ''))['runs'];
        $open = array_values(array_filter($runs, fn ($run) => $run['clearedAt'] === null));
        $this->assertEqualsCanonicalizing([$ids[2], $ids[7]], array_column($open, 'id'));
        $this->assertSame(1, array_column($open, null, 'id')[$ids[2]]['counts']['failed']);
        $failedItems = $this->json($this->call('GET', "/runs/{$ids[2]}/items", 1, [], ['status' => 'failed']))['items'];
        $this->assertSame('argument_missing', $failedItems[0]['errors'][0]['code']);

        // Pushing again does nothing to what is already saved.
        $this->assertSame([], $this->json($this->call('POST', '/runs/push-all', 1, ['ids' => [$ids[0]]]))['results']);
        $this->assertSame(422, $this->call('POST', '/runs/push-all', 1, ['ids' => ['x']])->getStatusCode());
    }

    #[Test]
    public function the_budget_is_never_exceeded(): void
    {
        $this->call('POST', '/keys/openai', 1, ['key' => 'sk-x']);
        $this->answerBatches();

        $budget = 0.02;
        $started = $this->json($this->call('POST', '/runs', 1, ['locales' => ['nl'], 'reasons' => ['missing'], 'provider' => 'openai', 'model' => 'gpt-test', 'budget' => $budget]));
        $id = $started['runs'][0]['id'];

        for ($i = 0; $i < 50; $i++) {
            $run = $this->json($this->call('POST', "/runs/$id/step"));
            if ($run['run']['status'] !== 'running' && $run['run']['status'] !== 'queued') {
                break;
            }
        }

        $this->assertSame('paused', $run['run']['status']);
        $this->assertSame('budget', $run['run']['error']);
        $this->assertLessThanOrEqual($budget, $run['run']['spent']);
        $this->assertGreaterThan(0, $run['counts']['pending']);

        // The admin raises the cap and the run carries on; a cap below what
        // was already spent is refused.
        $this->assertSame(422, $this->call('POST', "/runs/$id/resume", 1, ['budget' => 0.001])->getStatusCode());
        $resumed = $this->json($this->call('POST', "/runs/$id/resume", 1, ['budget' => 50]));
        $this->assertSame('queued', $resumed['run']['status']);
        $this->assertSame(50.0, (float) $resumed['run']['budget']);
        $this->assertSame('review', $this->finish($id)['run']['status']);
    }

    #[Test]
    public function a_broken_translation_can_never_be_accepted(): void
    {
        $this->call('POST', '/keys/openai', 1, ['key' => 'sk-x']);
        $this->answerBatches();

        $id = $this->json($this->call('POST', '/runs', 1, ['locales' => ['nl'], 'namespaces' => ['core'], 'reasons' => ['missing'], 'provider' => 'openai', 'model' => 'gpt-test', 'budget' => 5]))['runs'][0]['id'];
        $this->finish($id);

        $item = $this->database()->table('phrasebook_items')->where('run_id', $id)->where('source', 'like', '%{%')->first();
        $this->assertNotNull($item);

        foreach (['kapot', '<script>alert(1)</script>'.$item->source, '=> core.ref.delete', $item->source.' <img src=x onerror=alert(1)>'] as $bad) {
            $response = $this->call('PATCH', "/runs/$id/items/{$item->id}", 1, ['translation' => $bad, 'status' => 'accepted']);
            $this->assertSame(422, $response->getStatusCode(), $bad);
        }

        $this->assertSame('XX: '.$item->source, $this->database()->table('phrasebook_items')->where('id', $item->id)->value('translation'));

        // An item can only be reached through its own run.
        $other = $this->json($this->call('POST', '/runs', 1, ['locales' => ['fr'], 'namespaces' => ['core'], 'reasons' => ['missing'], 'provider' => 'openai', 'model' => 'gpt-test', 'budget' => 5]));
        $this->assertSame(404, $this->call('PATCH', '/runs/'.$other['runs'][0]['id']."/items/{$item->id}", 1, ['status' => 'accepted'])->getStatusCode());
    }

    #[Test]
    public function a_custom_endpoint_on_this_machine_needs_the_admins_say_so(): void
    {
        $this->setting(Settings::PREFIX.'base_urls', '{"custom":"http://127.0.0.1:11434/v1"}');
        $models = $this->json($this->call('GET', '/models/custom'));
        $this->assertSame('local_disabled', $models['error']['detail']);
        $this->assertSame([], $this->http->sent);

        $settings = $this->app()->getContainer()->make(\Flarum\Settings\SettingsRepositoryInterface::class);
        $settings->set(Settings::PREFIX.'base_urls', '{"custom":"http://169.254.169.254/latest"}');
        $settings->set(Settings::PREFIX.'allow_local', '1');

        $models = $this->json($this->call('GET', '/models/custom', 1, [], ['refresh' => '1']));
        $this->assertSame('blocked_address', $models['error']['detail']);
        $this->assertSame([], $this->http->sent);
    }

    #[Test]
    public function locales_and_inputs_are_validated(): void
    {
        foreach (['../../etc', 'en', 'de;x', str_repeat('a', 30)] as $locale) {
            $this->assertSame(422, $this->call('GET', '/scan', 1, [], ['locale' => $locale])->getStatusCode(), $locale);
        }

        $base = ['locales' => ['nl'], 'reasons' => ['missing'], 'provider' => 'openai', 'model' => 'gpt-test', 'budget' => 1];
        $this->assertSame(422, $this->call('POST', '/runs', 1, ['provider' => 'nope'] + $base)->getStatusCode());
        $this->assertSame(422, $this->call('POST', '/runs', 1, ['tone' => 'rude'] + $base)->getStatusCode());
        $this->assertSame(422, $this->call('POST', '/runs', 1, ['budget' => -1] + $base)->getStatusCode());
        $this->assertSame(422, $this->call('POST', '/runs', 1, $base)->getStatusCode(), 'no key saved');
        $this->assertSame(422, $this->call('POST', '/runs', 1, ['model' => 'unpriced'] + $base)->getStatusCode(), 'no price');
    }

    #[Test]
    public function on_a_queue_a_run_is_a_chain_of_one_batch_jobs_that_backs_off(): void
    {
        $this->call('POST', '/keys/openai', 1, ['key' => 'sk-x']);
        $this->answerBatches();
        $id = $this->json($this->call('POST', '/runs', 1, ['locales' => ['nl'], 'reasons' => ['missing'], 'provider' => 'openai', 'model' => 'gpt-test', 'budget' => 5]))['runs'][0]['id'];

        $queue = new class extends \Illuminate\Queue\NullQueue {
            /** @var list<array{0: int, 1: mixed}> */
            public array $pushed = [];

            public function push($job, $data = '', $queue = null)
            {
                $this->pushed[] = [0, $job];
            }

            public function later($delay, $job, $data = '', $queue = null)
            {
                $this->pushed[] = [$delay, $job];
            }
        };

        $container = $this->app()->getContainer();
        $container->instance(Http::class, $this->http);
        $job = new \ErnestDefoe\Phrasebook\Job\ProcessRun($id);
        $job->handle($container->make(\ErnestDefoe\Phrasebook\Run\Processor::class), $queue);

        // One batch done, the next job queued straight away.
        $this->assertCount(1, $this->http->sent);
        $this->assertSame([0], array_column($queue->pushed, 0));
        $this->assertSame($id, $queue->pushed[0][1]->runId);

        // A rate limit: the next job waits as long as the provider asked.
        $limited = new FakeHttp();
        $limited->answer(429, ['error' => ['message' => 'slow down']], ['retry-after' => '42']);
        $container->instance(Http::class, $limited);
        $container->forgetInstance(\ErnestDefoe\Phrasebook\Provider\Factory::class);
        $job->handle($container->make(\ErnestDefoe\Phrasebook\Run\Processor::class), $queue);

        $this->assertSame('waiting', $this->database()->table('phrasebook_runs')->where('id', $id)->value('status'));
        $this->assertGreaterThanOrEqual(40, $queue->pushed[1][0]);
        $this->assertLessThanOrEqual(42, $queue->pushed[1][0]);
    }

    /**
     * A model whose call runs $during (the admin clicking something) before it answers.
     */
    private function slowModel(\Closure $during): void
    {
        $this->http = new class($during) extends FakeHttp {
            public function __construct(private \Closure $during)
            {
                parent::__construct();
            }

            protected function send(string $method, array $target, array $headers, ?string $body, int $timeout): \ErnestDefoe\Phrasebook\Net\Response
            {
                ($this->during)();
                $items = json_decode(json_decode((string) $body, true)['messages'][1]['content'], true);

                return new \ErnestDefoe\Phrasebook\Net\Response(200, [], (string) json_encode([
                    'choices' => [['finish_reason' => 'stop', 'message' => ['content' => json_encode(['translations' => array_map(fn ($i) => ['id' => $i['id'], 'text' => 'XX: '.$i['text']], $items)])]]],
                    'usage' => ['prompt_tokens' => 10, 'completion_tokens' => 10],
                ]));
            }
        };
    }

    #[Test]
    public function stopping_a_run_while_a_batch_is_out_stops_it(): void
    {
        $this->call('POST', '/keys/openai', 1, ['key' => 'sk-x']);
        $id = $this->json($this->call('POST', '/runs', 1, ['locales' => ['nl'], 'reasons' => ['missing'], 'provider' => 'openai', 'model' => 'gpt-test', 'budget' => 5]))['runs'][0]['id'];

        $this->slowModel(fn () => $this->database()->table('phrasebook_runs')->where('id', $id)->update(['status' => 'cancelled']));
        $run = $this->json($this->call('POST', "/runs/$id/step"));

        $this->assertSame('cancelled', $run['run']['status']);
        $this->assertSame('cancelled', $this->database()->table('phrasebook_runs')->where('id', $id)->value('status'));
    }

    #[Test]
    public function deleting_a_run_while_a_batch_is_out_is_not_an_error(): void
    {
        $this->call('POST', '/keys/openai', 1, ['key' => 'sk-x']);
        $id = $this->json($this->call('POST', '/runs', 1, ['locales' => ['nl'], 'reasons' => ['missing'], 'provider' => 'openai', 'model' => 'gpt-test', 'budget' => 5]))['runs'][0]['id'];

        $this->slowModel(function () use ($id) {
            $this->database()->table('phrasebook_items')->where('run_id', $id)->delete();
            $this->database()->table('phrasebook_runs')->where('id', $id)->delete();
        });

        $response = $this->call('POST', "/runs/$id/step");
        $this->assertNotSame(500, $response->getStatusCode(), (string) $response->getBody());
        $this->assertSame(0, $this->database()->table('phrasebook_items')->where('run_id', $id)->count());
    }

    #[Test]
    public function a_translation_that_no_longer_fits_the_current_english_is_not_saved(): void
    {
        $this->call('POST', '/keys/openai', 1, ['key' => 'sk-x']);
        $this->answerBatches();
        $id = $this->json($this->call('POST', '/runs', 1, ['locales' => ['nl'], 'namespaces' => ['core'], 'reasons' => ['missing'], 'provider' => 'openai', 'model' => 'gpt-test', 'budget' => 5]))['runs'][0]['id'];
        $this->finish($id);
        $this->call('POST', "/runs/$id/accept-all");

        // As if the run had been made before an update renamed {username}:
        // the stored English and translation say {name}, the forum's says {username}.
        $item = $this->database()->table('phrasebook_items')->where('run_id', $id)->where('source', 'like', '%{username}%')->where('status', 'accepted')->first();
        $this->database()->table('phrasebook_items')->where('id', $item->id)->update([
            'source' => str_replace('{username}', '{name}', $item->source),
            'translation' => str_replace('{username}', '{name}', $item->translation),
        ]);

        $saved = $this->json($this->call('POST', "/runs/$id/save"));
        $this->assertSame(1, $saved['skipped']);
        $this->assertFalse($this->database()->table('fof_linguist_strings')->where('key', $item->key)->exists());

        $export = (string) $this->call('POST', '/export', 1, ['locale' => 'nl', 'format' => 'yaml'])->getBody();
        $this->assertStringNotContainsString((string) \Symfony\Component\Yaml\Yaml::dump(['x' => str_replace('{username}', '{name}', $item->translation)]) === '' ? '' : str_replace('{username}', '{name}', $item->translation), $export);
    }
}
