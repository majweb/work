<?php

namespace Tests\Feature\Admin;

use App\Models\Aplication;
use App\Models\Article;
use App\Models\Banner;
use App\Models\Candidate;
use App\Models\CvClassic;
use App\Models\Firm;
use App\Models\NewsletterCampaign;
use App\Models\Product;
use App\Models\User;
use App\Notifications\ApplicationMadeNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Spatie\Permission\Models\Role;
use Tests\Concerns\CreatesProjects;
use Tests\TestCase;

/**
 * Pełne usuwanie firmy z panelu admina: wszystko, co należy do firmy, znika (rekordy i pliki),
 * a dane innych firm i pracowników zostają nietknięte i ich strony dalej działają.
 */
class FirmPurgeTest extends TestCase
{
    use CreatesProjects;
    use RefreshDatabase;

    private User $admin;

    private User $firm;

    private User $recruiter;

    private User $worker;

    private User $otherFirm;

    /** Identyfikatory danych firmy, które mają zniknąć. */
    private array $doomed = [];

    /** Identyfikatory danych, które muszą zostać. */
    private array $kept = [];

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
        Storage::fake('local');
        Http::fake();

        foreach (['admin', 'firm', 'recruit', 'worker'] as $role) {
            Role::findOrCreate($role, 'web');
        }

        $this->admin = $this->user('admin');
        $this->firm = $this->user('firm', ['name' => 'Firma do usunięcia']);
        $this->recruiter = $this->user('recruit', ['recruiter_from_firm_id' => $this->firm->id]);
        $this->worker = $this->user('worker');
        $this->otherFirm = $this->user('firm', ['name' => 'Inna firma']);
        Firm::factory()->create(['user_id' => $this->otherFirm->id]);
    }

    private function user(string $role, array $attributes = []): User
    {
        $user = User::factory()->create($attributes);
        $user->assignRole($role);

        return $user;
    }

    private function file(string $name = 'plik.txt'): UploadedFile
    {
        return UploadedFile::fake()->create($name, 1, 'text/plain');
    }

    private function now(): array
    {
        return ['created_at' => now(), 'updated_at' => now()];
    }

    /**
     * Firma z pełnym "składem" na portalu + dane innej firmy i pracownika, które muszą przetrwać.
     */
    private function seedFirmWithEverything(): void
    {
        // --- Profil firmy: media, wideo, certyfikat premium, kliknięcia, historia punktów
        $firmProfile = Firm::factory()->create([
            'user_id' => $this->firm->id,
            'video' => 'firms/video.mp4',
            'premium_certificate_path' => 'certificates/premium.pdf',
        ]);
        Storage::disk('public')->put('firms/video.mp4', 'x');
        Storage::disk('local')->put('certificates/premium.pdf', 'x');
        Storage::disk('local')->put('certificates/old.pdf', 'x');
        $firmProfile->addMedia($this->file('logo.txt'))->toMediaCollection('firms_logo');
        DB::table('premium_certificate_histories')->insert(['firm_id' => $firmProfile->id, 'certificate_path' => 'certificates/old.pdf', 'level' => 1, 'generated_at' => now()] + $this->now());
        DB::table('firm_clicks')->insert(['firm_id' => $firmProfile->id, 'type' => 'www'] + $this->now());
        DB::table('point_histories')->insert(['user_id' => $this->firm->id, 'type' => 'add', 'action_name' => 'test', 'points' => 10, 'balance_after' => 10] + $this->now());

        // Zdjęcie profilowe rekrutera, sesja, konto społecznościowe, token API
        Storage::disk('public')->put('profile-photos/recruiter.jpg', 'x');
        $this->recruiter->forceFill(['profile_photo_path' => 'profile-photos/recruiter.jpg'])->save();
        DB::table('sessions')->insert(['id' => Str::random(40), 'user_id' => $this->firm->id, 'payload' => '', 'last_activity' => time()]);
        DB::table('connected_accounts')->insert(['user_id' => $this->firm->id, 'provider' => 'google', 'provider_id' => '123'] + $this->now());
        $this->firm->createToken('api');

        // --- Ogłoszenia: firmy i rekrutera
        $project = $this->createProject($this->firm);
        $recruiterProject = $this->createProject($this->firm, ['recruiter_id' => $this->recruiter->id]);
        DB::table('project_questions')->insert(['project_id' => $project->id, 'user_id' => $this->worker->id, 'content' => 'Pytanie?', 'answer_time' => 7] + $this->now());

        // --- Aplikacja pracownika otwarta przez firmę, status zmieniony przez rekrutera (przyczyna błędu 1451)
        $aplication = Aplication::forceCreate([
            'user_id' => $this->firm->id,
            'recruiter_id' => $this->recruiter->id,
            'aplication_user_id' => $this->worker->id,
            'project_id' => $recruiterProject->id,
            'opened_by_user_id' => $this->firm->id,
            'status_changed_by_user_id' => $this->recruiter->id,
        ] + $this->now());
        $aplication->addMedia($this->file('cv.txt'))->toMediaCollection('aplications_cvFile');
        DB::table('application_notes')->insert(['application_id' => $aplication->id, 'content' => 'Notatka'] + $this->now());

        $cvClassic = CvClassic::forceCreate($this->cvClassicData($recruiterProject->id, ['aplication_id' => $aplication->id]));
        $cvClassic->addMedia($this->file('photo.txt'))->toMediaCollection('aplications_cvClassic_photo');

        Storage::disk('public')->put('cv_audio/a.mp3', 'x');
        Storage::disk('public')->put('cv_video/v.mp4', 'x');
        DB::table('cv_audio')->insert(['project_id' => $recruiterProject->id, 'user_id' => $this->worker->id, 'aplication_id' => $aplication->id, 'file_path' => 'cv_audio/a.mp3'] + $this->now());
        DB::table('cv_videos')->insert(['project_id' => $recruiterProject->id, 'user_id' => $this->worker->id, 'aplication_id' => $aplication->id, 'file_path' => 'cv_video/v.mp4'] + $this->now());

        // --- Baza kandydatów firmy
        $candidate = Candidate::forceCreate(['name' => 'Jan', 'surname' => 'Kowalski', 'email' => 'jan@example.com', 'phone' => '123', 'created_by_id' => $this->recruiter->id] + $this->now());
        $candidate->addMedia($this->file('kandydat.txt'))->toMediaCollection('candidate_cv_files');
        DB::table('candidate_evidence')->insert(['candidate_id' => $candidate->id, 'external_company' => json_encode([])] + $this->now());
        $questionId = DB::table('candidate_questions')->insertGetId(['question' => 'Prawo jazdy?', 'created_by_id' => $this->firm->id] + $this->now());
        DB::table('candidate_answers')->insert(['candidate_question_id' => $questionId, 'candidate_id' => $candidate->id] + $this->now());
        $tagId = DB::table('tags')->insertGetId(['user_id' => $this->firm->id, 'name' => 'VIP'] + $this->now());
        DB::table('candidate_tag')->insert(['candidate_id' => $candidate->id, 'tag_id' => $tagId]);
        DB::table('candidate_project')->insert(['candidate_id' => $candidate->id, 'project_id' => $project->id] + $this->now());
        DB::table('external_companies')->insert(['name' => 'Klient firmy', 'user_id' => $this->firm->id] + $this->now());

        // --- Artykuł firmy z komentarzem pracownika
        $article = Article::forceCreate(['user_id' => $this->firm->id, 'title' => 'Artykuł firmy', 'content' => 'Treść', 'category' => []] + $this->now());
        $article->addMedia($this->file('okladka.txt'))->toMediaCollection('articles');
        DB::table('comments')->insert(['article_id' => $article->id, 'user_id' => $this->worker->id, 'content' => 'Komentarz pracownika'] + $this->now());

        // --- Komentarz firmy pod CUDZYM artykułem + odpowiedź pracownika (parent_id bez klucza obcego)
        $foreignArticle = Article::forceCreate(['user_id' => $this->otherFirm->id, 'title' => 'Artykuł innej firmy', 'content' => 'Treść', 'category' => []] + $this->now());
        $firmCommentId = DB::table('comments')->insertGetId(['article_id' => $foreignArticle->id, 'user_id' => $this->firm->id, 'content' => 'Komentarz firmy'] + $this->now());
        $replyId = DB::table('comments')->insertGetId(['article_id' => $foreignArticle->id, 'user_id' => $this->worker->id, 'parent_id' => $firmCommentId, 'content' => 'Odpowiedź'] + $this->now());
        $keptCommentId = DB::table('comments')->insertGetId(['article_id' => $foreignArticle->id, 'user_id' => $this->worker->id, 'content' => 'Niezależny komentarz'] + $this->now());

        // --- Baner, pakiet, zamówienie bez faktury, zgłoszenie
        $banner = Banner::forceCreate(['user_id' => $this->firm->id, 'url' => 'https://example.com', 'lang' => []] + $this->now());
        $banner->addMedia($this->file('baner.txt'))->toMediaCollection('banners');
        $product = Product::factory()->create();
        DB::table('change_products')->insert(['user_id' => $this->firm->id, 'product_id' => $product->id] + $this->now());
        $orderId = DB::table('orders')->insertGetId(['user_id' => $this->firm->id, 'payment_type' => 'card', 'amount' => 10, 'paid_date' => now()] + $this->now());
        DB::table('order_products')->insert(['order_id' => $orderId, 'product_id' => $product->id] + $this->now());
        DB::table('tickets')->insert(['user_id' => $this->recruiter->id, 'subject' => 'Pomoc', 'content' => 'Treść', 'type' => 'other'] + $this->now());

        // --- Komunikator + powiadomienia u pracownika linkujące do usuwanych danych
        $conversationId = DB::table('conversations')->insertGetId(['employer_id' => $this->firm->id, 'worker_id' => $this->worker->id, 'project_id' => $project->id] + $this->now());
        DB::table('messages')->insert(['conversation_id' => $conversationId, 'sender_id' => $this->worker->id, 'body' => 'Dzień dobry'] + $this->now());
        $this->notification($this->worker, ApplicationMadeNotification::class, ['aplication' => $aplication->id, 'project_title' => 'Oferta']);
        $this->notification($this->worker, 'App\\Notifications\\NewMessageNotification', ['type' => 'messenger_message', 'conversation_id' => $conversationId]);
        $this->notification($this->firm, ApplicationMadeNotification::class, ['aplication' => $aplication->id]);
        DB::table('external_responses')->insert(['email' => 'szef@example.com', 'token' => Str::random(32), 'aplication_ids' => json_encode([$aplication->id]), 'sender_id' => $this->firm->id] + $this->now());

        // --- Dane, które MUSZĄ zostać: oferta i aplikacja pracownika do innej firmy, jego CV, powiadomienie
        $otherProject = $this->createProject($this->otherFirm);
        $otherAplication = Aplication::forceCreate([
            'user_id' => $this->otherFirm->id,
            'recruiter_id' => $this->otherFirm->id,
            'aplication_user_id' => $this->worker->id,
            'project_id' => $otherProject->id,
            'opened_by_user_id' => $this->otherFirm->id,
        ] + $this->now());
        $otherAplication->addMedia($this->file('cv-inny.txt'))->toMediaCollection('aplications_cvFile');
        $workerCv = CvClassic::forceCreate($this->cvClassicData($otherProject->id, ['worker_id' => $this->worker->id]));
        $keptNotificationId = $this->notification($this->worker, ApplicationMadeNotification::class, ['aplication' => $otherAplication->id]);

        // --- Kampania newslettera z ofertą usuwanej firmy i ofertą innej firmy
        $campaign = NewsletterCampaign::forceCreate(['subject' => 'Oferty', 'title' => 'Oferty', 'content' => 'Treść', 'offer_ids' => [$project->id, $otherProject->id]] + $this->now());

        $this->doomed = compact('project', 'recruiterProject', 'aplication', 'cvClassic', 'candidate', 'article', 'banner', 'conversationId', 'firmCommentId', 'replyId', 'orderId', 'tagId', 'questionId') + ['firmProfile' => $firmProfile];
        $this->kept = compact('otherProject', 'otherAplication', 'workerCv', 'foreignArticle', 'keptCommentId', 'keptNotificationId', 'campaign');
    }

    private function cvClassicData(int $projectId, array $overrides = []): array
    {
        return array_merge([
            'project_id' => $projectId,
            'birthday' => '1990-01-01',
            'city' => 'Rybnik',
            'postal' => '44-200',
            'cvStandardType' => 1,
            'experiences' => [],
            'educations' => [],
            'courses' => [],
            'langs' => [],
            'skills' => [],
        ], $this->now(), $overrides);
    }

    private function notification(User $user, string $type, array $data): string
    {
        $id = (string) Str::uuid();
        DB::table('notifications')->insert(['id' => $id, 'type' => $type, 'notifiable_type' => User::class, 'notifiable_id' => $user->id, 'data' => json_encode($data)] + $this->now());

        return $id;
    }

    public function test_admin_purges_firm_with_all_its_content_and_files(): void
    {
        $this->seedFirmWithEverything();
        $doomedMediaIds = Media::whereNot(fn ($q) => $q->where('model_type', Aplication::class)->where('model_id', $this->kept['otherAplication']->id))->pluck('id');
        $keptMedia = $this->kept['otherAplication']->getFirstMedia('aplications_cvFile');

        $this->actingAs($this->admin)
            ->delete(route('admin.firms.destroy', $this->firm))
            ->assertRedirect(route('admin.firms.index'))
            ->assertSessionMissing('flash.bannerStyle');

        // Konta
        $this->assertModelMissing($this->firm);
        $this->assertModelMissing($this->recruiter);
        $this->assertModelExists($this->worker);
        $this->assertModelExists($this->otherFirm);

        // Ogłoszenia, aplikacje i wszystko pod nimi
        $this->assertModelMissing($this->doomed['project']);
        $this->assertModelMissing($this->doomed['recruiterProject']);
        $this->assertModelMissing($this->doomed['aplication']);
        $this->assertModelMissing($this->doomed['cvClassic']);
        $this->assertModelMissing($this->doomed['candidate']);
        $this->assertModelMissing($this->doomed['article']);
        $this->assertModelMissing($this->doomed['banner']);
        $this->assertModelMissing($this->doomed['firmProfile']);

        foreach ([
            'application_notes', 'cv_audio', 'cv_videos', 'candidate_evidence', 'candidate_answers', 'candidate_questions',
            'candidate_tag', 'candidate_project', 'tags', 'external_companies', 'change_products', 'orders', 'order_products',
            'premium_certificate_histories', 'firm_clicks', 'project_questions', 'external_responses', 'messages',
        ] as $table) {
            $this->assertDatabaseEmpty($table);
        }

        $this->assertDatabaseMissing('conversations', ['id' => $this->doomed['conversationId']]);
        $this->assertDatabaseMissing('comments', ['id' => $this->doomed['firmCommentId']]);
        $this->assertDatabaseMissing('comments', ['id' => $this->doomed['replyId']]);
        $this->assertDatabaseMissing('tickets', ['user_id' => $this->recruiter->id]);
        $this->assertDatabaseMissing('point_histories', ['user_id' => $this->firm->id]);
        $this->assertDatabaseMissing('sessions', ['user_id' => $this->firm->id]);
        $this->assertDatabaseMissing('connected_accounts', ['user_id' => $this->firm->id]);
        $this->assertDatabaseMissing('personal_access_tokens', ['tokenable_id' => $this->firm->id]);
        $this->assertDatabaseMissing('model_has_roles', ['model_type' => User::class, 'model_id' => $this->firm->id]);
        $this->assertDatabaseMissing('model_has_roles', ['model_type' => User::class, 'model_id' => $this->recruiter->id]);

        // Powiadomienia linkujące do usuniętych danych zniknęły, pozostałe zostały
        $this->assertSame(1, DB::table('notifications')->count());
        $this->assertDatabaseHas('notifications', ['id' => $this->kept['keptNotificationId']]);

        // Newsletter: usunięta oferta wyleciała z polecanych, oferta innej firmy została
        $this->assertSame([$this->kept['otherProject']->id], $this->kept['campaign']->fresh()->offer_ids);

        // Pliki usuniętej firmy zniknęły z dysków
        $this->assertSame(0, Media::whereIn('id', $doomedMediaIds)->count());
        Storage::disk('public')->assertMissing(['firms/video.mp4', 'cv_audio/a.mp3', 'cv_video/v.mp4', 'profile-photos/recruiter.jpg']);
        Storage::disk('local')->assertMissing(['certificates/premium.pdf', 'certificates/old.pdf']);

        // Dane innej firmy i pracownika są nietknięte
        $this->assertModelExists($this->kept['otherProject']);
        $this->assertModelExists($this->kept['otherAplication']);
        $this->assertModelExists($this->kept['workerCv']);
        $this->assertModelExists($this->kept['foreignArticle']);
        $this->assertDatabaseHas('comments', ['id' => $this->kept['keptCommentId']]);
        $this->assertModelExists($keptMedia);
        Storage::disk('public')->assertExists($keptMedia->getPathRelativeToRoot());
    }

    public function test_site_pages_still_work_after_purge(): void
    {
        $this->seedFirmWithEverything();

        $this->actingAs($this->admin)->delete(route('admin.firms.destroy', $this->firm))->assertRedirect();

        // Pracownik: aplikacje, powiadomienia, komunikator
        $this->actingAs($this->worker)->get(route('worker.aplications'))->assertOk();
        $this->actingAs($this->worker)->getJson(route('notifications.index'))->assertSuccessful();
        $this->actingAs($this->worker)->get(route('messages.index'))->assertOk();

        // Admin: lista firm, aplikacje, kampania newslettera
        $this->actingAs($this->admin)->get(route('admin.firms.index'))->assertOk();
        $this->actingAs($this->admin)->get(route('admin.aplicationsA.index'))->assertOk();
        $this->actingAs($this->admin)->get(route('admin.newsletter-campaigns.show', $this->kept['campaign']))->assertOk();

        // Front: lista ofert, artykuł z komentarzami, profil innej firmy; profil usuniętej firmy = 404
        \App\Models\Page::forceCreate(['id' => 12, 'name' => 'projects', 'title' => ['pl' => 'Oferty']]);
        $this->kept['foreignArticle']->forceFill(['active' => true, 'active_admin' => true])->save();
        $this->get(route('front.projects'))->assertOk();
        $this->get(route('front.articles.single', $this->kept['foreignArticle']))->assertOk();
        $this->get(route('front.firms.single', $this->otherFirm))->assertOk();
        $this->get(route('front.firms.single', $this->firm->id))->assertNotFound();
        $this->get(route('front.projects.single', $this->doomed['project']->id))->assertNotFound();
    }

    public function test_firm_with_invoices_or_transactions_cannot_be_deleted(): void
    {
        Firm::factory()->create(['user_id' => $this->firm->id]);
        DB::table('transactions')->insert(['user_id' => $this->recruiter->id, 'status' => 'paid', 'price' => 10, 'session_id' => 'x', 'credits' => 10] + $this->now());

        $this->actingAs($this->admin)
            ->delete(route('admin.firms.destroy', $this->firm))
            ->assertSessionHas('flash.bannerStyle', 'danger');

        $this->assertModelExists($this->firm);
        $this->assertModelExists($this->recruiter);
    }

    public function test_non_firm_user_cannot_be_deleted_through_firm_endpoint(): void
    {
        $this->actingAs($this->admin)
            ->delete(route('admin.firms.destroy', $this->worker))
            ->assertSessionHas('flash.bannerStyle', 'danger');

        $this->assertModelExists($this->worker);
    }

    public function test_preview_lists_what_will_be_deleted(): void
    {
        $this->seedFirmWithEverything();

        $this->actingAs($this->admin)
            ->getJson(route('admin.firms.deletePreview', $this->firm))
            ->assertOk()
            ->assertJson([
                'recruiters' => 1,
                'projects' => 2,
                'aplications' => 1,
                'candidates' => 1,
                'articles' => 1,
                'banners' => 1,
                'conversations' => 1,
                'external_companies' => 1,
                'blockers' => [],
            ]);

        $this->assertModelExists($this->firm);
    }

    public function test_only_admin_can_purge_firm(): void
    {
        $this->actingAs($this->otherFirm)->delete(route('admin.firms.destroy', $this->firm))->assertForbidden();
        $this->actingAs($this->otherFirm)->getJson(route('admin.firms.deletePreview', $this->firm))->assertForbidden();

        $this->assertModelExists($this->firm);
    }

    public function test_command_dry_run_deletes_nothing_and_force_deletes_everything(): void
    {
        $this->seedFirmWithEverything();

        $this->artisan('firm:purge', ['user' => $this->firm->id, '--dry-run' => true])->assertSuccessful();
        $this->assertModelExists($this->firm);
        $this->assertModelExists($this->doomed['project']);

        $this->artisan('firm:purge', ['user' => $this->firm->id, '--force' => true])->assertSuccessful();
        $this->assertModelMissing($this->firm);
        $this->assertModelMissing($this->doomed['project']);
        $this->assertModelExists($this->kept['otherAplication']);
    }

    public function test_failure_rolls_back_everything_and_keeps_files(): void
    {
        $this->seedFirmWithEverything();

        // Wymuszamy błąd na samym końcu (przy kasowaniu konta firmy)
        User::deleting(function (User $user) {
            if ($user->id === $this->firm->id) {
                throw new \RuntimeException('Symulowany błąd');
            }
        });

        try {
            app(\App\Services\FirmPurgeService::class)->purge($this->firm);
            $this->fail('Oczekiwano wyjątku');
        } catch (\RuntimeException $e) {
            $this->assertSame('Symulowany błąd', $e->getMessage());
        }

        $this->assertModelExists($this->firm);
        $this->assertModelExists($this->recruiter);
        $this->assertModelExists($this->doomed['project']);
        $this->assertModelExists($this->doomed['aplication']);
        $this->assertSame($this->firm->id, $this->doomed['aplication']->fresh()->opened_by_user_id);
        Storage::disk('public')->assertExists(['firms/video.mp4', 'cv_audio/a.mp3', 'profile-photos/recruiter.jpg']);
        $this->assertNotNull($this->doomed['article']->fresh()->getFirstMedia('articles'));
        Storage::disk('public')->assertExists($this->doomed['article']->fresh()->getFirstMedia('articles')->getPathRelativeToRoot());
    }
}
