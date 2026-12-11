<?php

namespace Tests\Feature\Newsletter;

use App\Jobs\SyncNewsletterSubscriber;
use App\Models\Category;
use App\Models\Country;
use App\Models\Newsletter;
use App\Models\NewsletterCampaign;
use App\Models\NewsletterCampaignLocale;
use App\Models\User;
use App\Services\Newsletter\NewsletterRenderer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use OpenAI\Laravel\Facades\OpenAI;
use OpenAI\Responses\Chat\CreateResponse;
use RuntimeException;
use Spatie\Permission\Models\Role;
use Tests\Concerns\CreatesProjects;
use Tests\TestCase;

class NewsletterCampaignTest extends TestCase
{
    use CreatesProjects;
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['admin', 'admin-sub', 'firm'] as $role) {
            Role::firstOrCreate(['name' => $role]);
        }
        $this->admin = User::factory()->create();
        $this->admin->assignRole('admin');

        config([
            'services.getresponse.api_key' => 'test-key',
            'services.getresponse.base_url' => 'https://gr.test/v3',
            'services.getresponse.from_field_id' => 'FROM1',
            'services.getresponse.list_prefix' => 'w4y_',
        ]);
    }

    private function fakeGetResponse(): void
    {
        $lists = 0;
        Http::fake([
            'gr.test/v3/campaigns*' => function (Request $request) use (&$lists) {
                if ($request->method() === 'GET') {
                    return Http::response([]);
                }

                // POST campaigns/{id} - zmiana ustawień istniejącej listy
                return str_ends_with(parse_url($request->url(), PHP_URL_PATH), '/campaigns')
                    ? Http::response(['campaignId' => 'LIST'.(++$lists), 'name' => $request['name']], 201)
                    : Http::response(['campaignId' => basename(parse_url($request->url(), PHP_URL_PATH))]);
            },
            'gr.test/v3/contacts' => Http::response(null, 202),
            'gr.test/v3/newsletters' => Http::response(['newsletterId' => 'NL1'], 201),
        ]);
    }

    private function fakeTranslation(array $overrides = []): void
    {
        $translated = $overrides + [
            'subject' => 'Neue Jobs in Deutschland',
            'title' => 'Neue Jobs',
            'content' => '<p>Hallo!</p>',
            'cta_text' => 'Alle Angebote ansehen',
            'offers_heading' => 'Empfohlene Angebote',
            'offer_button' => 'Ansehen',
            'footer_commercial' => 'Diese Nachricht ist eine Handelsinformation.',
            'footer_controller' => 'Verantwortlicher / Absender: Work 4 You Global OÜ, Narva mnt 13-27, 10151 Tallinn, Registernummer: 17504644, E-Mail: contact@work4you.global.',
            'footer_rights' => 'Sie haben das Recht auf Auskunft, Berichtigung und Löschung Ihrer Daten.',
            'footer_unsubscribe' => 'Sie können sich jederzeit kostenlos abmelden, indem Sie <a href="[[remove]]">hier abmelden</a> klicken.',
            'footer_privacy' => 'Details finden Sie in unserer <a href="{{privacy_url}}">Datenschutzerklärung</a>.',
            'unsubscribe_text' => 'Abmelden',
        ];

        OpenAI::fake([CreateResponse::fake(['choices' => [['message' => ['content' => json_encode($translated)]]]])]);
    }

    private function campaignPayload(array $overrides = []): array
    {
        return $overrides + [
            'subject' => 'Nowe oferty pracy w Niemczech',
            'title' => 'Nowe oferty',
            'content' => '<p>Dzień dobry!</p>',
            'cta_text' => 'Zobacz wszystkie oferty',
            'cta_url' => 'https://work4you.global/projects',
        ];
    }

    public function test_subscribing_stores_language_and_consent(): void
    {
        $this->fakeGetResponse();

        $this->post(route('newsletter.store'), ['email' => 'jan@example.com', 'agreements' => []])->assertRedirect();

        $subscriber = Newsletter::where('email', 'jan@example.com')->firstOrFail();
        $this->assertContains($subscriber->locale, config('langsShorts'));
        $this->assertNotNull($subscriber->ip_address);
        $this->assertArrayHasKey('accepted_at', $subscriber->consents);

        // Nowy subskrybent trafia do GetResponse od razu, bez czekania na cogodzinną synchronizację
        $this->assertNotNull($subscriber->getresponse_synced_at);
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/contacts') && $r['email'] === 'jan@example.com');
    }

    public function test_failed_immediate_sync_leaves_subscriber_for_hourly_sync(): void
    {
        Http::fake(['gr.test/v3/*' => Http::response(['message' => 'Server error'], 500)]);
        $subscriber = Newsletter::create(['email' => 'a@example.com', 'country_code' => 'pl', 'locale' => 'pl']);

        try {
            SyncNewsletterSubscriber::dispatchSync($subscriber);
            $this->fail('Błąd GetResponse powinien zostać zgłoszony, żeby kolejka ponowiła zadanie');
        } catch (RuntimeException) {
        }

        $this->assertNull($subscriber->fresh()->getresponse_synced_at);
        $this->artisan('newsletter:sync-getresponse')->assertFailed();
        $this->assertNull($subscriber->fresh()->getresponse_synced_at);
    }

    public function test_language_for_existing_subscribers_comes_from_country(): void
    {
        Country::create(['lang' => 'cs', 'countryCode' => 'cz', 'name' => ['pl' => 'Czechy'], 'continent' => ['pl' => 'Europa']]);
        Country::create(['lang' => '["el","tr"]', 'countryCode' => 'cy', 'name' => ['pl' => 'Cypr'], 'continent' => ['pl' => 'Europa']]);

        $this->assertSame('cs', Newsletter::localeForCountryCode('cz'));
        $this->assertSame('el', Newsletter::localeForCountryCode('cy'));
        $this->assertSame('de', Newsletter::localeForCountryCode('de'));
        $this->assertSame('en', Newsletter::localeForCountryCode('xx'));
    }

    public function test_sync_command_adds_new_subscribers_to_language_lists(): void
    {
        $this->fakeGetResponse();
        Newsletter::create(['email' => 'a@example.com', 'country_code' => 'pl', 'locale' => 'pl']);
        Newsletter::create(['email' => 'b@example.com', 'country_code' => 'de', 'locale' => 'de']);

        $this->artisan('newsletter:sync-getresponse')->assertSuccessful();

        $this->assertSame(0, Newsletter::whereNull('getresponse_synced_at')->count());
        Http::assertSent(fn (Request $r) => $r->url() === 'https://gr.test/v3/campaigns' && $r->method() === 'POST' && $r['name'] === 'w4y_de'
            && $r['optinTypes']['api'] === 'single');
        // Lista (także istniejąca) ma zapis przez API bez potwierdzania mailem
        Http::assertSent(fn (Request $r) => preg_match('#/campaigns/LIST\d+$#', $r->url()) && $r['optinTypes'] === ['api' => 'single']);
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/contacts') && $r['email'] === 'b@example.com' && $r->hasHeader('X-Auth-Token', 'api-key test-key'));
    }

    public function test_campaign_creates_translated_drafts_only(): void
    {
        $this->fakeGetResponse();
        $this->fakeTranslation();
        Newsletter::create(['email' => 'a@example.com', 'country_code' => 'pl', 'locale' => 'pl']);
        Newsletter::create(['email' => 'b@example.com', 'country_code' => 'de', 'locale' => 'de']);

        $this->actingAs($this->admin)->post(route('admin.newsletter-campaigns.store'), $this->campaignPayload())->assertRedirect();

        $campaign = NewsletterCampaign::firstOrFail();
        $this->assertSame(
            ['de' => NewsletterCampaignLocale::STATUS_DRAFT_CREATED, 'pl' => NewsletterCampaignLocale::STATUS_DRAFT_CREATED],
            $campaign->locales()->orderBy('locale')->pluck('status', 'locale')->all()
        );

        $drafts = Http::recorded(fn (Request $r) => str_ends_with($r->url(), '/newsletters'));
        $this->assertCount(2, $drafts);
        foreach ($drafts as [$request]) {
            // Każdy newsletter musi być szkicem - inaczej GetResponse od razu by go wysłał
            $this->assertSame('draft', $request['type']);
            $this->assertStringContainsString('href="[[remove]]"', $request['content']['html']);
            $this->assertStringNotContainsString('{{', $request['content']['html']);
        }

        $german = collect($drafts)->first(fn ($pair) => $pair[0]['subject'] === 'Neue Jobs in Deutschland');
        $this->assertNotNull($german, 'Niemiecki szkic powinien mieć przetłumaczony temat');
        $this->assertStringContainsString('lang="de"', $german[0]['content']['html']);

        // Stopka prawna po niemiecku: link wypisu w akapicie i na dole, link do polityki prywatności, dane spółki
        $html = $german[0]['content']['html'];
        $this->assertStringContainsString('<a href="[[remove]]" target="_blank" style="color:#ffffff; text-decoration:underline;">hier abmelden</a>', $html);
        $this->assertStringContainsString('<a href="'.route('front.privacy').'" target="_blank" style="color:#ffffff; text-decoration:underline;">Datenschutzerklärung</a>', $html);
        $this->assertStringContainsString('Work 4 You Global OÜ, Narva mnt 13-27, 10151 Tallinn', $html);
        // Dolny wiersz linków usunięty - link wypisu jest tylko w akapicie
        $this->assertSame(1, substr_count($html, 'href="[[remove]]"'));
        $this->assertStringNotContainsString('>Abmelden</a>', $html);

        // Polski nie jest tłumaczony - jedno zapytanie do OpenAI (dla niemieckiego)
        OpenAI::assertSent(\OpenAI\Resources\Chat::class, fn ($method, $params) => str_contains($params['messages'][0]['content'], 'German'));
    }

    public function test_failed_translation_is_reported_and_can_be_retried(): void
    {
        $this->fakeGetResponse();
        // Odpowiedź bez wymaganych pól = błąd tłumaczenia
        OpenAI::fake([CreateResponse::fake(['choices' => [['message' => ['content' => '{"subject":"tylko temat"}']]]])]);
        Newsletter::create(['email' => 'b@example.com', 'country_code' => 'de', 'locale' => 'de']);

        $this->actingAs($this->admin)->post(route('admin.newsletter-campaigns.store'), $this->campaignPayload());

        $locale = NewsletterCampaignLocale::firstOrFail();
        $this->assertSame(NewsletterCampaignLocale::STATUS_FAILED, $locale->status);
        $this->assertStringContainsString('brak pól', $locale->error);

        $this->fakeTranslation();
        $this->actingAs($this->admin)->post(route('admin.newsletter-campaigns.retry', [$locale->newsletter_campaign_id, $locale->id]));

        $this->assertSame(NewsletterCampaignLocale::STATUS_DRAFT_CREATED, $locale->fresh()->status);
    }

    public function test_retry_with_translation_saved_before_new_footer_translates_only_footer(): void
    {
        $this->fakeGetResponse();
        Newsletter::create(['email' => 'b@example.com', 'country_code' => 'de', 'locale' => 'de']);
        $this->fakeTranslation();
        $this->actingAs($this->admin)->post(route('admin.newsletter-campaigns.store'), $this->campaignPayload());

        // Stan jak po błędzie GetResponse sprzed wdrożenia: tłumaczenie zapisane ze starą stopką, bez szkicu
        $locale = NewsletterCampaignLocale::firstOrFail();
        $old = array_diff_key($locale->translated, array_flip(NewsletterRenderer::FOOTER_KEYS)) + ['footer_reason' => 'Alt'];
        $locale->update(['translated' => $old, 'getresponse_newsletter_id' => null, 'status' => NewsletterCampaignLocale::STATUS_FAILED]);

        $this->fakeTranslation(['subject' => 'NIE POWINNO ZASTĄPIĆ TEMATU']);
        $this->actingAs($this->admin)->post(route('admin.newsletter-campaigns.retry', [$locale->newsletter_campaign_id, $locale->id]));

        $locale->refresh();
        $this->assertSame(NewsletterCampaignLocale::STATUS_DRAFT_CREATED, $locale->status);
        $this->assertSame('Neue Jobs in Deutschland', $locale->translated['subject']);
        $this->assertSame('Diese Nachricht ist eine Handelsinformation.', $locale->translated['footer_commercial']);
        // Do OpenAI poszły tylko brakujące teksty stopki
        OpenAI::assertSent(\OpenAI\Resources\Chat::class, function ($method, $params) {
            $sent = json_decode($params['messages'][1]['content'], true);

            return array_keys($sent) === NewsletterRenderer::FOOTER_KEYS;
        });
    }

    public function test_footer_keeps_only_known_links_and_escapes_text(): void
    {
        $campaign = new NewsletterCampaign($this->campaignPayload());
        $renderer = app(NewsletterRenderer::class);
        $texts = $renderer->sourceTexts($campaign);
        $texts['footer_privacy'] = 'Mehr in der <a href="{{privacy_url}}" onclick="x()">Datenschutzerklärung</a> & <a href="https://evil.test">hier</a><script>alert(1)</script>';

        $html = $renderer->render($campaign, 'de', $texts);

        $this->assertStringContainsString('<a href="'.route('front.privacy').'" target="_blank" style="color:#ffffff; text-decoration:underline;">Datenschutzerklärung</a> &amp; hier', $html);
        $this->assertStringNotContainsString('evil.test', $html);
        $this->assertStringNotContainsString('onclick', $html);
        $this->assertStringNotContainsString('<script>', $html);

        // Polska wersja (podgląd w panelu): pełna stopka z danymi spółki i oboma linkami
        $polish = $renderer->render($campaign, 'pl', $renderer->sourceTexts($campaign));
        $this->assertStringContainsString('Niniejsza wiadomość ma charakter informacji handlowej', $polish);
        $this->assertStringContainsString('numerem: 17504644, e-mail: contact@work4you.global.', $polish);
        $this->assertStringContainsString('klikając <a href="[[remove]]" target="_blank" style="color:#ffffff; text-decoration:underline;">Wypisz się tutaj</a>.', $polish);
        $this->assertStringContainsString('w naszej <a href="'.route('front.privacy').'"', $polish);
        $this->assertStringNotContainsString('{{', $polish);
        $this->assertStringNotContainsString('>work4you.global</a>', $polish);

        // Tłumaczenie zgubiło link wypisu w akapicie - doklejamy go, bo bez [[remove]] mail nie może wyjść
        $texts['footer_unsubscribe'] = 'Sie können sich jederzeit abmelden.';
        $texts['unsubscribe_text'] = 'Abmelden';
        $html = $renderer->render($campaign, 'de', $texts);
        $this->assertStringContainsString('Sie können sich jederzeit abmelden. <a href="[[remove]]" target="_blank" style="color:#ffffff; text-decoration:underline;">Abmelden</a>', $html);
    }

    public function test_campaign_requires_getresponse_key(): void
    {
        config(['services.getresponse.api_key' => null]);
        Newsletter::create(['email' => 'a@example.com', 'country_code' => 'pl', 'locale' => 'pl']);

        $this->actingAs($this->admin)
            ->post(route('admin.newsletter-campaigns.store'), $this->campaignPayload())
            ->assertSessionHasErrors('subject');

        $this->assertSame(0, NewsletterCampaign::count());
    }

    public function test_lists_show_portal_subscribers_against_getresponse_contacts(): void
    {
        Http::fake([
            'gr.test/v3/campaigns/LISTPL/contacts*' => Http::response(
                [['email' => 'Na.Liscie@example.com', 'createdOn' => '2026-10-15T08:00:00+0000'], ['email' => 'reczny@example.com', 'createdOn' => null]],
                200,
                ['TotalCount' => '2', 'TotalPages' => '1'],
            ),
            'gr.test/v3/campaigns*' => Http::response([
                ['campaignId' => 'LISTPL', 'name' => 'w4y_pl', 'createdOn' => null],
                ['campaignId' => 'OTHER', 'name' => 'marketing', 'createdOn' => null],
            ]),
        ]);
        Newsletter::create(['email' => 'na.liscie@example.com', 'country_code' => 'pl', 'locale' => 'pl', 'getresponse_synced_at' => now()]);
        Newsletter::create(['email' => 'odrzucony@example.com', 'country_code' => 'pl', 'locale' => 'pl', 'getresponse_synced_at' => now()]);
        Newsletter::create(['email' => 'nowy@example.com', 'country_code' => 'pl', 'locale' => 'pl']);

        $this->actingAs($this->admin)->get(route('admin.newsletter-lists.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Admin/NewsletterCampaigns/Lists')
                ->has('lists', 1)
                ->where('lists.0', ['locale' => 'pl', 'list_name' => 'w4y_pl', 'subscribers' => 3, 'pending' => 1, 'contacts' => 2]));

        $this->actingAs($this->admin)->get(route('admin.newsletter-lists.show', 'pl'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Admin/NewsletterCampaigns/ListContacts')
                ->where('contactsCount', 2)
                ->where('pendingCount', 1)
                ->where('subscribers.data.0.status', 'pending')
                ->where('subscribers.data.1.status', 'missing')
                ->where('subscribers.data.2.status', 'on_list')
                ->where('onlyInGetResponse.0.email', 'reczny@example.com'));
    }

    public function test_pending_subscribers_of_language_can_be_synced_from_panel(): void
    {
        $this->fakeGetResponse();
        Newsletter::create(['email' => 'a@example.com', 'country_code' => 'pl', 'locale' => 'pl']);
        Newsletter::create(['email' => 'b@example.com', 'country_code' => 'de', 'locale' => 'de']);

        $this->actingAs($this->admin)->post(route('admin.newsletter-lists.sync', 'pl'))->assertRedirect();

        $this->assertNotNull(Newsletter::where('email', 'a@example.com')->value('getresponse_synced_at'));
        $this->assertNull(Newsletter::where('email', 'b@example.com')->value('getresponse_synced_at'));
    }

    public function test_deleting_subscriber_removes_contact_from_newsletter_lists_only(): void
    {
        Http::fake([
            'gr.test/v3/contacts?*' => Http::response([
                ['contactId' => 'C1', 'email' => 'Jan@example.com', 'campaign' => ['name' => 'w4y_pl']],
                ['contactId' => 'C2', 'email' => 'jan@example.com', 'campaign' => ['name' => 'marketing']],
                ['contactId' => 'C3', 'email' => 'jan@example.com.pl', 'campaign' => ['name' => 'w4y_pl']],
            ]),
            'gr.test/v3/contacts/*' => Http::response(null, 204),
        ]);
        $subscriber = Newsletter::create(['email' => 'jan@example.com', 'country_code' => 'pl', 'locale' => 'pl', 'getresponse_synced_at' => now()]);

        $this->actingAs($this->admin)->delete(route('admin.newsletter-subscribers.destroy', $subscriber))->assertRedirect();

        $this->assertModelMissing($subscriber);
        Http::assertSent(fn (Request $r) => $r->method() === 'DELETE' && str_ends_with($r->url(), '/contacts/C1'));
        // Inne listy w GetResponse i inne adresy zostają
        Http::assertNotSent(fn (Request $r) => $r->method() === 'DELETE' && preg_match('#/contacts/C[23]$#', $r->url()));
    }

    public function test_subscriber_stays_when_getresponse_fails(): void
    {
        Http::fake(['gr.test/v3/*' => Http::response(['message' => 'Server error'], 500)]);
        $subscriber = Newsletter::create(['email' => 'jan@example.com', 'country_code' => 'pl', 'locale' => 'pl', 'getresponse_synced_at' => now()]);

        $this->actingAs($this->admin)->delete(route('admin.newsletter-subscribers.destroy', $subscriber))->assertRedirect();

        $this->assertModelExists($subscriber);
    }

    public function test_only_admin_can_delete_subscriber(): void
    {
        Http::fake();
        $subscriber = Newsletter::create(['email' => 'jan@example.com', 'country_code' => 'pl', 'locale' => 'pl']);
        $firm = User::factory()->create();
        $firm->assignRole('firm');

        $this->actingAs($firm)->delete(route('admin.newsletter-subscribers.destroy', $subscriber))->assertForbidden();
        $this->assertModelExists($subscriber);
        Http::assertNothingSent();
    }

    public function test_all_subscribers_page_is_in_newsletter_section(): void
    {
        Newsletter::create(['email' => 'jan@example.com', 'country_code' => 'pl', 'locale' => 'pl']);

        $this->actingAs($this->admin)->get(route('admin.newsletter.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Admin/NewsletterCampaigns/Subscribers')
                ->where('newsletters.data.0.locale', 'pl')
                ->where('languageNames.pl', fn ($name) => filled($name)));
    }

    public function test_guide_pdf_is_downloadable_by_admins_only(): void
    {
        $this->actingAs($this->admin)->get(route('admin.newsletter-campaigns.guide'))
            ->assertOk()
            ->assertHeader('content-type', 'application/pdf');

        $firm = User::factory()->create();
        $firm->assignRole('firm');
        $this->actingAs($firm)->get(route('admin.newsletter-campaigns.guide'))->assertForbidden();
    }

    public function test_access_for_admins_and_sub_admins_only(): void
    {
        $subAdmin = User::factory()->create();
        $subAdmin->syncRoles(['admin', 'admin-sub']);
        $firm = User::factory()->create();
        $firm->assignRole('firm');

        $this->actingAs($subAdmin)->get(route('admin.newsletter-campaigns.index'))->assertOk();
        $this->actingAs($firm)->get(route('admin.newsletter-campaigns.index'))->assertForbidden();
    }

    public function test_admin_pages_and_preview_render(): void
    {
        $this->fakeGetResponse();
        $this->fakeTranslation();
        Newsletter::create(['email' => 'a@example.com', 'country_code' => 'pl', 'locale' => 'pl']);
        $this->actingAs($this->admin)->post(route('admin.newsletter-campaigns.store'), $this->campaignPayload());
        $campaign = NewsletterCampaign::firstOrFail();
        $locale = $campaign->locales()->firstOrFail();

        $this->actingAs($this->admin)->get(route('admin.newsletter-campaigns.index'))
            ->assertInertia(fn ($page) => $page->component('Admin/NewsletterCampaigns/Index')->has('campaigns.data', 1)->where('audience.0.locale', 'pl'));
        $this->actingAs($this->admin)->get(route('admin.newsletter-campaigns.create'))
            ->assertInertia(fn ($page) => $page->component('Admin/NewsletterCampaigns/Create')->where('getResponseConfigured', true));
        $this->actingAs($this->admin)->get(route('admin.newsletter-campaigns.show', $campaign))
            ->assertInertia(fn ($page) => $page->component('Admin/NewsletterCampaigns/Show')->where('languageNames.pl', 'Polski'));

        $this->actingAs($this->admin)->post(route('admin.newsletter-campaigns.preview'), ['title' => 'Podgląd testowy'])
            ->assertOk()->assertSee('Podgląd testowy', false);
        $this->actingAs($this->admin)->get(route('admin.newsletter-campaigns.locale-preview', [$campaign, $locale]))
            ->assertOk()->assertSee('Nowe oferty pracy w Niemczech', false);
    }

    public function test_renderer_handles_offers_rtl_and_missing_button(): void
    {
        $project = $this->createProject($this->admin, [
            'position' => ['name' => 'Magazynier', 'allTranslations' => ['title' => ['pl' => 'Magazynier', 'ar' => 'أمين مستودع']]],
            'countryWork' => ['name' => 'Niemcy', 'countryCode' => 'de', 'allTranslations' => ['pl' => 'Niemcy', 'ar' => 'ألمانيا']],
            'cityWork' => 'Monachium',
            'basicSalaryFrom' => 2800,
            'currency' => ['name' => 'EUR'],
            'salary_type' => 'brutto',
        ]);
        $campaign = new NewsletterCampaign($this->campaignPayload(['cta_text' => null, 'cta_url' => null, 'offer_ids' => [$project->id]]));
        $renderer = app(NewsletterRenderer::class);

        $html = $renderer->render($campaign, 'ar', $renderer->sourceTexts($campaign));

        $this->assertStringContainsString('dir="rtl"', $html);
        $this->assertStringContainsString('أمين مستودع', $html);
        $this->assertStringContainsString('2 800 EUR', $html);
        $this->assertStringNotContainsString('<!-- Główny przycisk -->', $html);
        $this->assertStringNotContainsString('{{', $html);
    }

    public function test_renderer_shows_categories_in_recipient_language(): void
    {
        $category = Category::create(['title' => ['pl' => 'Handlowa', 'de' => 'Handel', 'en' => 'commercial']]);
        $campaign = new NewsletterCampaign($this->campaignPayload(['category_ids' => [$category->id]]));
        $renderer = app(NewsletterRenderer::class);

        $this->assertArrayHasKey('categories_heading', $renderer->sourceTexts($campaign));

        $german = $renderer->render($campaign, 'de', $renderer->sourceTexts($campaign));
        $this->assertStringContainsString('>Handel</a>', $german);
        $this->assertStringContainsString(e(route('front.projects', ['category' => $category->id])), $german);
        $this->assertStringContainsString('<!-- Główny przycisk -->', $german);

        // Brak tłumaczenia nazwy - angielska, z wielkiej litery
        $this->assertStringContainsString('>Commercial</a>', $renderer->render($campaign, 'sq', $renderer->sourceTexts($campaign)));

        // Bez branż sekcja znika, a nagłówek branż nie jest tłumaczony
        $plain = new NewsletterCampaign($this->campaignPayload());
        $this->assertArrayNotHasKey('categories_heading', $renderer->sourceTexts($plain));
        $this->assertStringNotContainsString('CATEGORIES', $renderer->render($plain, 'pl', $renderer->sourceTexts($plain)));
    }

    public function test_only_main_categories_can_be_recommended(): void
    {
        $parent = Category::create(['title' => ['pl' => 'Handlowa']]);
        $child = Category::create(['title' => ['pl' => 'Sprzedawca'], 'parent_id' => $parent->id]);

        $this->actingAs($this->admin)
            ->post(route('admin.newsletter-campaigns.store'), $this->campaignPayload(['category_ids' => [$child->id]]))
            ->assertSessionHasErrors('category_ids.0');
    }

    public function test_drafts_are_created_only_for_selected_languages(): void
    {
        $this->fakeGetResponse();
        $this->fakeTranslation();
        Newsletter::create(['email' => 'a@example.com', 'country_code' => 'pl', 'locale' => 'pl']);
        Newsletter::create(['email' => 'b@example.com', 'country_code' => 'de', 'locale' => 'de']);

        $this->actingAs($this->admin)
            ->post(route('admin.newsletter-campaigns.store'), $this->campaignPayload(['locales' => []]))
            ->assertSessionHasErrors('locales');
        $this->assertSame(0, NewsletterCampaign::count());

        $this->actingAs($this->admin)
            ->post(route('admin.newsletter-campaigns.store'), $this->campaignPayload(['locales' => ['de', 'xx']]))
            ->assertRedirect();

        $this->assertSame(['de'], NewsletterCampaign::firstOrFail()->locales()->pluck('locale')->all());
        $this->assertCount(1, Http::recorded(fn (Request $r) => str_ends_with($r->url(), '/newsletters')));
    }
}
