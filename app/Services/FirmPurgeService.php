<?php

namespace App\Services;

use App\Models\Aplication;
use App\Models\Article;
use App\Models\Banner;
use App\Models\Candidate;
use App\Models\CandidateEvidence;
use App\Models\CandidateQuestion;
use App\Models\ChangeProduct;
use App\Models\Comment;
use App\Models\Conversation;
use App\Models\CvAudio;
use App\Models\CvClassic;
use App\Models\CvVideo;
use App\Models\ExternalCompany;
use App\Models\ExternalResponse;
use App\Models\Firm;
use App\Models\Invoice;
use App\Models\NewsletterCampaign;
use App\Models\Order;
use App\Models\OrderProduct;
use App\Models\PremiumCertificateHistory;
use App\Models\Project;
use App\Models\Tag;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

/**
 * Całkowite usunięcie firmy z portalu: konto firmy, jej rekruterzy, ogłoszenia,
 * aplikacje do tych ogłoszeń, kandydaci, artykuły, banery, pliki itd.
 *
 * Zasady:
 * - firmy z transakcjami lub fakturami nie usuwamy (obowiązek przechowywania dokumentów),
 * - wszystko w bazie dzieje się w jednej transakcji - błąd = nic nie zostaje usunięte,
 * - pliki (media Spatie, nagrania, wideo, certyfikaty, zdjęcia profilowe) kasujemy dopiero po commicie,
 * - sprzątamy też odwołania bez kluczy obcych (JSON-y, powiadomienia, role), żeby nigdzie
 *   na stronie nie zostały wiszące identyfikatory.
 */
class FirmPurgeService
{
    /**
     * Powody, dla których firmy nie można usunąć (pusta tablica = można).
     */
    public function blockers(User $firm): array
    {
        $reasons = [];

        if (! $firm->hasRole('firm')) {
            $reasons[] = 'Ten użytkownik nie jest firmą.';

            return $reasons;
        }

        $userIds = $this->userIds($firm);

        if (Transaction::whereIn('user_id', $userIds)->exists()) {
            $reasons[] = 'Firma posiada transakcje.';
        }

        if (Invoice::whereIn('user_id', $userIds)->exists()) {
            $reasons[] = 'Firma posiada faktury.';
        }

        return $reasons;
    }

    /**
     * Podgląd: co zostanie usunięte.
     */
    public function preview(User $firm): array
    {
        $userIds = $this->userIds($firm);
        $projectIds = $this->projectIds($userIds);
        $aplicationIds = $this->aplicationIds($userIds, $projectIds);

        return [
            'recruiters' => $userIds->count() - 1,
            'projects' => $projectIds->count(),
            'aplications' => $aplicationIds->count(),
            'candidates' => Candidate::whereIn('created_by_id', $userIds)->count(),
            'articles' => Article::whereIn('user_id', $userIds)->count(),
            'banners' => Banner::whereIn('user_id', $userIds)->count(),
            'conversations' => Conversation::whereIn('employer_id', $userIds)->count(),
            'external_companies' => ExternalCompany::whereIn('user_id', $userIds)->count(),
            'blockers' => $this->blockers($firm),
        ];
    }

    /**
     * Usuwa firmę i wszystko, co do niej należy. Zwraca liczniki usuniętych danych.
     *
     * @throws \RuntimeException gdy firmy nie można usunąć
     */
    public function purge(User $firm): array
    {
        if ($reasons = $this->blockers($firm)) {
            throw new \RuntimeException(implode(' ', $reasons));
        }

        $summary = $this->preview($firm);
        unset($summary['blockers']);

        /** @var Collection<int, int> $mediaIds */
        $mediaIds = collect();
        $files = ['public' => collect(), 'local' => collect()];
        $profilePhotos = collect();
        $crmUserIds = collect();

        DB::transaction(function () use ($firm, &$mediaIds, &$files, &$profilePhotos, &$crmUserIds) {
            $userIds = $this->userIds($firm);
            $users = User::whereIn('id', $userIds)->get();
            $projectIds = $this->projectIds($userIds);
            $aplicationIds = $this->aplicationIds($userIds, $projectIds);

            $deleteModel = function (HasMedia $model) use (&$mediaIds) {
                $mediaIds = $mediaIds->merge($model->media()->pluck('id'));
                $model->deletePreservingMedia();
            };

            // 1. Odwołania "kto otworzył / zmienił status" (klucze bez ON DELETE) - przyczyna błędu 1451.
            Aplication::whereIn('opened_by_user_id', $userIds)->update(['opened_by_user_id' => null]);
            Aplication::whereIn('status_changed_by_user_id', $userIds)->update(['status_changed_by_user_id' => null]);

            // 2. Nagrania audio/wideo do aplikacji i ogłoszeń firmy (pliki na dysku public).
            foreach ([CvAudio::class, CvVideo::class] as $recordingClass) {
                $recordings = $recordingClass::query()
                    ->where(fn ($q) => $q->whereIn('aplication_id', $aplicationIds)->orWhereIn('project_id', $projectIds))
                    ->get();
                $files['public'] = $files['public']->merge($recordings->pluck('file_path'));
                $recordingClass::whereIn('id', $recordings->pluck('id'))->delete();
            }

            // 3. CV klasyczne podpięte pod aplikacje/ogłoszenia firmy (media + cache przez observer).
            CvClassic::query()
                ->where(fn ($q) => $q->whereIn('aplication_id', $aplicationIds)->orWhereIn('project_id', $projectIds))
                ->get()
                ->each($deleteModel);

            // 4. Aplikacje (media CV; notatki usuną się kaskadowo).
            Aplication::whereIn('id', $aplicationIds)->get()->each($deleteModel);

            // 5. Kandydaci z bazy firmy (media CV; odpowiedzi, tagi, przypięcia do ogłoszeń - kaskadowo).
            $candidateIds = Candidate::whereIn('created_by_id', $userIds)->pluck('id');
            CandidateEvidence::whereIn('candidate_id', $candidateIds)->delete();
            Candidate::whereIn('id', $candidateIds)->get()->each($deleteModel);
            CandidateQuestion::whereIn('created_by_id', $userIds)->delete();

            // 6. Ogłoszenia (observer czyści cache list i pojedynczych ofert).
            Project::whereIn('id', $projectIds)->get()->each->delete();
            $this->removeOffersFromNewsletterCampaigns($projectIds);

            // 7. Firmy zewnętrzne, tagi, pakiety, zamówienia bez faktur.
            ExternalCompany::whereIn('user_id', $userIds)->delete();
            Tag::whereIn('user_id', $userIds)->delete();
            ChangeProduct::whereIn('user_id', $userIds)->get()->each->delete();
            $orderIds = Order::whereIn('user_id', $userIds)->pluck('id');
            OrderProduct::whereIn('order_id', $orderIds)->delete();
            Order::whereIn('id', $orderIds)->delete();

            // 8. Artykuły (najpierw wersje językowe, potem źródłowe) i banery.
            Article::whereIn('user_id', $userIds)->orderByRaw('source_article_id IS NULL')->get()->each($deleteModel);
            Banner::whereIn('user_id', $userIds)->get()->each($deleteModel);

            // 9. Komentarze firmy na cudzych artykułach razem z odpowiedziami (parent_id nie ma klucza obcego).
            $this->deleteCommentsWithReplies(Comment::whereIn('user_id', $userIds)->pluck('id'));

            // 10. Komunikator: rozmowy firmy i powiadomienia o nich u pracowników.
            $conversationIds = Conversation::whereIn('employer_id', $userIds)->pluck('id');
            Conversation::whereIn('id', $conversationIds)->delete();

            // 11. Zaproszenia do zewnętrznej oceny aplikacji wysłane przez firmę.
            ExternalResponse::whereIn('sender_id', $userIds)->delete();

            // 12. Powiadomienia: firmy/rekruterów oraz cudze, które linkują do usuniętych danych.
            $this->deleteNotifications($userIds, $aplicationIds, $conversationIds);

            // 13. Profil firmy (logo i galeria w mediach, wideo, certyfikat premium).
            $firmModels = Firm::whereIn('user_id', $userIds)->get();
            foreach ($firmModels as $firmModel) {
                $files['public']->push($firmModel->video);
                $files['local']->push($firmModel->premium_certificate_path);
                $files['local'] = $files['local']->merge(
                    PremiumCertificateHistory::where('firm_id', $firmModel->id)->pluck('certificate_path')
                );
                $deleteModel($firmModel);
            }

            // 14. Konta: najpierw rekruterzy, na końcu firma.
            $users->sortBy(fn (User $u) => $u->id === $firm->id ? 1 : 0)->each(function (User $user) use (&$profilePhotos, &$crmUserIds) {
                $profilePhotos->push($user->profile_photo_path);
                if ($user->hasRole('firm')) {
                    $crmUserIds->push($user->id);
                }

                $user->tokens()->delete();
                $user->roles()->detach();
                $user->permissions()->detach();
                DB::table('connected_accounts')->where('user_id', $user->id)->delete();
                DB::table('sessions')->where('user_id', $user->id)->delete();
                $user->delete();
            });
        });

        // Po commicie: pliki i powiadomienie CRM. Błędy tu już nie cofają usunięcia z bazy.
        Media::whereIn('id', $mediaIds->unique())->cursor()->each(fn (Media $media) => $media->delete());

        foreach ($files as $disk => $paths) {
            $paths = $paths->filter()->unique()->values()->all();
            if ($paths) {
                Storage::disk($disk)->delete($paths);
            }
        }

        $photos = $profilePhotos->filter()->unique()->values()->all();
        if ($photos) {
            Storage::disk(config('jetstream.profile_photo_disk', 'public'))->delete($photos);
        }

        $this->notifyCrm($crmUserIds);
        $this->bumpProjectsListCache();

        return $summary;
    }

    /**
     * Firma + jej rekruterzy.
     */
    private function userIds(User $firm): Collection
    {
        return User::where('recruiter_from_firm_id', $firm->id)
            ->pluck('id')
            ->prepend($firm->id)
            ->unique()
            ->values();
    }

    private function projectIds(Collection $userIds): Collection
    {
        return Project::query()
            ->where(fn ($q) => $q->whereIn('user_id', $userIds)->orWhereIn('recruiter_id', $userIds))
            ->pluck('id');
    }

    private function aplicationIds(Collection $userIds, Collection $projectIds): Collection
    {
        return Aplication::query()
            ->where(fn ($q) => $q->whereIn('project_id', $projectIds)
                ->orWhereIn('user_id', $userIds)
                ->orWhereIn('recruiter_id', $userIds)
                ->orWhereIn('aplication_user_id', $userIds))
            ->pluck('id');
    }

    /**
     * Kampanie newslettera trzymają ID polecanych ofert w JSON-ie - usuwamy z nich skasowane ogłoszenia,
     * inaczej zapis kampanii nie przejdzie walidacji (exists:projects,id).
     */
    private function removeOffersFromNewsletterCampaigns(Collection $projectIds): void
    {
        if ($projectIds->isEmpty()) {
            return;
        }

        $deleted = $projectIds->map(fn ($id) => (int) $id)->all();

        NewsletterCampaign::whereNotNull('offer_ids')->get()->each(function (NewsletterCampaign $campaign) use ($deleted) {
            $offerIds = $campaign->offer_ids ?? [];
            $kept = array_values(array_filter($offerIds, fn ($id) => ! in_array((int) $id, $deleted, true)));

            if (count($kept) !== count($offerIds)) {
                $campaign->forceFill(['offer_ids' => $kept])->saveQuietly();
            }
        });
    }

    private function deleteCommentsWithReplies(Collection $commentIds): void
    {
        $all = collect();
        $level = $commentIds;

        while ($level->isNotEmpty()) {
            $all = $all->merge($level);
            $level = Comment::whereIn('parent_id', $level)->whereNotIn('id', $all)->pluck('id');
        }

        if ($all->isNotEmpty()) {
            Comment::whereIn('id', $all->unique())->delete();
        }
    }

    private function deleteNotifications(Collection $userIds, Collection $aplicationIds, Collection $conversationIds): void
    {
        DB::table('notifications')
            ->where('notifiable_type', User::class)
            ->whereIn('notifiable_id', $userIds)
            ->delete();

        if ($aplicationIds->isNotEmpty()) {
            DB::table('notifications')
                ->where('type', \App\Notifications\ApplicationMadeNotification::class)
                ->whereIn('data->aplication', $aplicationIds->all())
                ->delete();
        }

        if ($conversationIds->isNotEmpty()) {
            DB::table('notifications')
                ->whereIn('data->conversation_id', $conversationIds->all())
                ->delete();
        }
    }

    private function notifyCrm(Collection $userIds): void
    {
        if (! config('services.crm.url') || ! config('services.crm.key')) {
            return;
        }

        foreach ($userIds as $userId) {
            try {
                $user = new User;
                $user->id = $userId;
                app(CrmService::class)->notifyAccountDeleted($user);
            } catch (\Throwable $e) {
                Log::error('CRM Deletion Notification Error: '.$e->getMessage());
            }
        }
    }

    private function bumpProjectsListCache(): void
    {
        $version = Cache::get('projects_list_version', 1);
        Cache::forever('projects_list_version', (int) $version + 1);
    }
}
