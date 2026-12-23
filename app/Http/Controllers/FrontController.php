<?php

namespace App\Http\Controllers;

use App\Events\AplicationMakeEvent;
use App\Http\Requests\AplicationRequest;
use App\Http\Requests\ReportIllegalContentRequest;
use App\Http\Requests\StoreFoundationRequest;
use App\Http\Resources\BannerResource;
use App\Http\Resources\CategoryWithArticlesResource;
use App\Http\Resources\FrontArticleResource;
use App\Http\Resources\FrontUserResource;
use App\Http\Resources\MultiselectResource;
use App\Http\Resources\MultiselectResourceCountry;
use App\Http\Resources\MultiselectWithoutDetailResource;
use App\Http\Resources\NewestArticleArticlesPageResource;
use App\Http\Resources\PageResource;
use App\Mail\ContactFormMarkdownMail;
use App\Mail\ReportIllegalContentMail;
use App\Models\Agreement;
use App\Models\Aplication;
use App\Models\Article;
use App\Models\Banner;
use App\Models\Category;
use App\Models\Country;
use App\Models\CvClassic;
use App\Models\Firm;
use App\Models\Foundation;
use App\Models\FoundationCategory;
use App\Models\IpEmailBlock;
use App\Models\Page;
use App\Models\Partner;
use App\Models\Project;
use App\Models\TemporaryFile;
use App\Models\User;
use App\Services\DictionaryService;
use App\Services\Helper;
use App\Services\SearchStatisticService;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\View;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class FrontController extends Controller
{
    public function articles()
    {
        // Najnowszy artykuł — zabezpieczenie przed brakiem rekordów
        $latestArticle = Article::active()
            ->with('user:id,name') // Pobieramy autora
            ->lang()
            ->latest()
            ->first();

        $newest = $latestArticle
            ? new NewestArticleArticlesPageResource($latestArticle)
            : null;

        // 3 najnowsze artykuły
        $most3Articles = NewestArticleArticlesPageResource::collection(
            Article::active()->lang()->limit(3)->get()
        );

        // Bannery
        $banners = BannerResource::collection(
            Banner::withActiveBanner()->get()
        );

        // Wszystkie unikalne kategorie z JSON
        $categories = Article::active()
            ->lang()
            ->select(
                DB::raw('DISTINCT JSON_UNQUOTE(JSON_EXTRACT(category, "$.value")) as value'),
                DB::raw('JSON_UNQUOTE(JSON_EXTRACT(category, "$.name")) as name')
            )
            ->get();

        // Grupa artykułów po kategoriach
        $recentArticles = Article::active()->lang()->latest()->get();

        $grouped = $recentArticles
            ->map(function ($article, $index) {
                $article->index = $index; // dodajemy index do artykułu
                $article->category = collect($article->category ?? []);

                return $article;
            })
            ->flatMap(function ($article) {
                $categories = $article->category;
                if (isset($categories['value'])) {
                    $categories = [$categories];
                }

                return collect($categories)->map(fn ($cat) => [
                    'value' => $cat['value'],
                    'name' => $cat['name'],
                    'article' => $article,
                ]);
            })
            ->groupBy('value')
            ->map(fn ($items) => [
                'name' => $items->first()['name'],
                'value' => $items->first()['value'],
                'articles' => $items->pluck('article')->take(3),
            ])
            ->values();

        $page = Page::findOrFail(4);

        return inertia()->render('Front/Articles', [
            'banners' => $banners,
            'newest' => $newest,
            'categories' => $categories,
            'most3Articles' => $most3Articles,
            'page' => $page ? new PageResource($page) : null,
            'grouped' => CategoryWithArticlesResource::collection($grouped),
            'newsletterAgreements' => \App\Models\Agreement::where('type', 'newsletter')->where('is_active', true)->whereNull('parent_id')->with('children')->get(['id', 'title', 'description', 'help_text', 'is_required']),
        ]);
    }

    public function groupArticles($category)
    {
        $articles = Article::active()
            ->with('user:id,name')
            ->lang()
            ->whereJsonContains('category', ['value' => (int) $category])
            ->latest()
            ->limit(10)
            ->get();

        // Pobranie nazwy kategorii z pierwszego artykułu (jeśli istnieje)
        $categoryName = optional($articles->first())->category['name'] ?? 'Nieznana kategoria';

        // Podział na sekcje 2,3,2,3...
        $sectionPattern = [2, 3]; // wzór sekcji
        $sections = [];
        $index = 0;

        while ($index < $articles->count()) {
            foreach ($sectionPattern as $count) {
                $section = $articles->slice($index, $count)->values();
                if ($section->isNotEmpty()) {
                    // Zastosuj Resource do pojedynczych artykułów w sekcji
                    $sections[] = NewestArticleArticlesPageResource::collection($section);
                }
                $index += $count;
                if ($index >= $articles->count()) {
                    break;
                }
            }
        }
        $page = Page::findOrFail(4);

        return inertia()->render('Front/ArticlesGroup', [
            'category' => $category,
            'categoryName' => $categoryName,
            'page' => $page ? new PageResource($page) : null,
            'sections' => $sections, // każda sekcja już ma Resource
            'newsletterAgreements' => \App\Models\Agreement::where('type', 'newsletter')->where('is_active', true)->whereNull('parent_id')->with('children')->get(['id', 'title', 'description', 'help_text', 'is_required']),
        ]);
    }

    public function projects(SearchStatisticService $searchStatisticService, DictionaryService $dictionaryService)
    {
        $banners = BannerResource::collection(Banner::withActiveBanner()->get());

        $searchStatisticService->log(request()->all());

        // Pobieramy aktualną wersję cache dla listy projektów
        $version = Cache::get('projects_list_version', 1);

        // Tworzymy unikalny klucz na podstawie wersji, języka i wszystkich parametrów filtrowania
        // Dodajemy datę dzisiejszą do klucza, aby uniknąć problemów z cache w przypadku braku zmian w wersji
        $currentCountry = getSelectedCountry() ?: getLocalBrowserLang();
        // "l" - lista zawiera opcje filtra języka (stary cache bez nich nie jest używany po wdrożeniu)
        $cacheKey = "projects_list_l_v{$version}_".app()->getLocale()."_{$currentCountry}_".date('Y-m-d_H').'_'.md5(json_encode(request()->all()));
        $data = Cache::remember($cacheKey, now()->addMinutes(60), function () use ($dictionaryService) {
            $query = Project::with(['user.changeProducts', 'externalCompany'])
                ->whereHas('user', function ($q) {
                    $q->whereNull('user_blocked');
                });

            $this->whereMarket($query);

            $query->featured()
                ->active()
                ->newest();

            $lat = request('lat');
            $lng = request('lng');

            // Filtrowanie po promieniu (Haversine)
            $distance = (int) request('distance');
            $points = [];

            if ($distance > 0) {
                if ($lat && $lng) {
                    $points = [[(float) $lat, (float) $lng]];
                } elseif (request('city')) {
                    // Punkty odniesienia = lokalizacje aktywnych ofert w miejscowości o tej nazwie w wybranym kraju
                    // (tak jak lista miast w ProjectCityController). Promień liczymy od każdej z nich, a nie od średniej -
                    // przy kilku miejscowościach o tej samej nazwie średnia wypadałaby daleko od wszystkich.
                    // Zaokrąglenie do ~100 m ogranicza liczbę punktów w dużych miastach.
                    $points = Project::where('cityWork', request('city'))
                        ->active()
                        ->when(request('country'), fn ($q) => $q->whereJsonContains('countryWork', ['value' => (int) request('country')]))
                        ->whereNotNull('lat')
                        ->whereNotNull('lng')
                        ->selectRaw('ROUND(lat, 3) as lat, ROUND(lng, 3) as lng')
                        ->distinct()
                        ->toBase()
                        ->get()
                        ->map(fn ($point) => [(float) $point->lat, (float) $point->lng])
                        ->all();

                    if ($points) {
                        // Tylko informacyjnie dla frontu (props lat/lng, cityFront)
                        $lat = collect($points)->avg(0);
                        $lng = collect($points)->avg(1);
                    }
                }
            }

            if ($points) {
                $query->withinDistance($points, $distance);
            } else {
                // Filtrowanie po kraju i mieście (tylko jeśli nie szukamy po promieniu)
                if (request('country')) {
                    $query->whereJsonContains('countryWork', ['value' => (int) request('country')]);
                }

                if (request('city')) {
                    $query->where('cityWork', 'like', '%'.request('city').'%');
                }
            }

            // Filtrowanie po kategorii
            if (request('category')) {
                $categoryValues = explode(',', request('category'));
                $query->where(function ($q) use ($categoryValues) {
                    foreach ($categoryValues as $value) {
                        $q->orWhereJsonContains('category', ['value' => (int) $value]);
                    }
                });
            }

            // Filtrowanie po podkategorii
            if (request('categorySub')) {
                $categorySubValue = (int) request('categorySub');
                $query->whereJsonContains('categorySub', ['value' => $categorySubValue]);
            }

            // Filtrowanie po zawodzie
            if (request('profession')) {
                $professionValue = (int) request('profession');
                $query->whereJsonContains('profession', ['value' => $professionValue]);
            }

            // Filtrowanie po stanowisku
            if (request('position')) {
                $positionValue = (int) request('position');
                $query->where(function ($q) use ($positionValue) {
                    $q->whereJsonContains('position', ['value' => $positionValue])
                        ->orWhereJsonContains('profession', ['value' => $positionValue]);
                });
            }

            // Filtrowanie po szybkim wyszukiwaniu stanowiska
            if (request('searchPosition')) {
                $searchPositionValue = (int) request('searchPosition');
                $query->where(function ($q) use ($searchPositionValue) {
                    $q->whereJsonContains('position', ['value' => $searchPositionValue])
                        ->orWhereJsonContains('profession', ['value' => $searchPositionValue]);
                });
            }

            // Filtrowanie po trybie pracy
            if (request('workingMode')) {
                $workingModeId = (int) request('workingMode');
                $query->whereJsonContains('workingMode', ['value' => $workingModeId]);
            }

            if (request('experience')) {
                $experienceId = (int) request('experience');
                $query->whereJsonContains('experience', ['id' => $experienceId]);
            }

            // Filtrowanie po typie umowy
            if (request('typeOfContract')) {
                $typeOfContractId = (int) request('typeOfContract');
                $query->whereJsonContains('typeOfContract', ['id' => $typeOfContractId]);
            }

            // Filtrowanie po wymiarze pracy
            if (request('workLoad')) {
                $workLoadId = (int) request('workLoad');
                $query->whereJsonContains('workLoad', ['value' => $workLoadId]);
            }

            // Filtrowanie po niepełnosprawności
            if (request('disability_friendly')) {
                $query->where('disability_friendly', true);
            }

            // Filtrowanie po wymaganym języku - tylko języki z ofert wybranego rynku
            $languages = $this->marketLanguages();
            $languageFront = collect($languages)->firstWhere('value', (string) request('language'));
            if ($languageFront) {
                $query->whereJsonContains('langs', ['name' => ['value' => $languageFront['value']]]);
            }

            $projects = $query->paginate(5)->withQueryString();

            $countries = (new Helper)->makeCountriesToSelectHasProjectsByBrowserLang();

            // Pobierz opcje z pamięci podręcznej lub z bazy danych
            $workingModes = $dictionaryService->getWorkingModesForSelect();
            $experiences = $dictionaryService->getExperiencesForSelect();
            $typesOfContract = $dictionaryService->getTypesOfContractForSelect();
            $workLoads = $dictionaryService->getWorkLoadsForSelect();
            $distanceOptions = $dictionaryService->getDistanceOptions();

            $distanceFront = null;
            if (request()->has('distance') && request('distance') !== null && request('distance') !== '') {
                $distanceValue = request('distance');
                $distanceFront = collect($distanceOptions)->first(function ($option) use ($distanceValue) {
                    return $option['value'] == $distanceValue;
                });
            }

            $countryId = request('country');
            $cityValue = request('city');
            $country = null;
            if (request('country')) {
                $country = Country::where('id', request('country'))->first();
            }
            $cityFront = null;

            if ($countryId && $cityValue) {
                $cityFront = [
                    'name' => $cityValue,
                    'value' => $cityValue,
                    'countryCode' => $country->countryCode,
                    'lat' => $lat ? (float) $lat : null,
                    'lng' => $lng ? (float) $lng : null,
                ];
            } elseif ($cityValue) {
                $cityFront = [
                    'name' => $cityValue,
                    'value' => $cityValue,
                    'lat' => $lat ? (float) $lat : null,
                    'lng' => $lng ? (float) $lng : null,
                ];
            }

            $categoryFront = null;
            if (request('category')) {
                $categoryIds = explode(',', request('category'));
                $categories = Category::whereIn('id', $categoryIds)->get();
                $categoryFront = MultiselectWithoutDetailResource::collection($categories);
            }

            $categorySubFront = null;
            if (request('categorySub') && request('category') && ! str_contains(request('category'), ',')) {
                $categorySubFront = collect($this->getCategorySub(request('category'))->getData(true))
                    ->firstWhere('value', (int) request('categorySub'));
            }

            $professionFront = null;
            if (request('profession') && request('categorySub')) {
                $professionFront = collect($this->getProfessions(request('categorySub'))->getData(true))
                    ->firstWhere('value', (int) request('profession'));
            }

            $positionFront = null;
            if (request('position') && request('profession')) {
                $positionFront = collect($this->getPositions(request('profession'))->getData(true))
                    ->firstWhere('value', (int) request('position'));
            }

            $workingModeFront = null;
            if (request('workingMode')) {
                $workingModeFront = collect($workingModes)->firstWhere('value', (int) request('workingMode'));
            }

            $experienceFront = null;
            if (request('experience')) {
                $experienceFront = collect($experiences)->firstWhere('id', (int) request('experience'));
            }

            $typeOfContractFront = null;
            if (request('typeOfContract')) {
                $typeOfContractFront = collect($typesOfContract)->firstWhere('id', (int) request('typeOfContract'));
            }

            $workLoadFront = null;
            if (request('workLoad')) {
                $workLoadFront = collect($workLoads)->firstWhere('value', (int) request('workLoad'));
            }

            $searchPositionFront = null;
            if (request('searchPosition')) {
                $searchPositionId = (int) request('searchPosition');
                $category = Category::find($searchPositionId);
                if ($category) {
                    $searchPositionFront = [
                        'id' => $category->id,
                        'value' => $category->id,
                        'name' => $category->getTranslation('title', app()->getLocale()),
                        'path' => $category->ancestors->map(fn ($a) => [
                            'id' => $a->id,
                            'name' => $a->getTranslation('title', app()->getLocale()),
                        ])->toArray(),
                    ];
                }
            }

            return [
                'projects' => $projects,
                'countries' => $countries,
                'workingModes' => $workingModes,
                'experiences' => $experiences,
                'typesOfContract' => $typesOfContract,
                'workLoads' => $workLoads,
                'distanceOptions' => $distanceOptions,
                'countryFront' => $country ? new MultiselectResourceCountry($country) : null,
                'categoryFront' => $categoryFront,
                'categorySubFront' => $categorySubFront,
                'professionFront' => $professionFront,
                'positionFront' => $positionFront,
                'searchPositionFront' => $searchPositionFront,
                'workingModeFront' => $workingModeFront,
                'experienceFront' => $experienceFront,
                'typeOfContractFront' => $typeOfContractFront,
                'workLoadFront' => $workLoadFront,
                'cityFront' => $cityFront,
                'distanceFront' => $distanceFront,
                'disabilityFront' => (bool) request('disability_friendly'),
                'projectLanguages' => $languages,
                'languageFront' => $languageFront,
                'lat' => $lat,
                'lng' => $lng,
                'country' => $country,
                'countryLang' => request('countryLang'),
            ];
        });

        $page = Page::findOrFail(12);

        return inertia()->render('Front/Projects', array_merge($data, [
            'banners' => $banners,
            'page' => $page ? new PageResource($page) : null,
        ]));
    }

    /**
     * Oferty z wybranego rynku: z parametru countryLang albo rynku wybranego w nagłówku.
     */
    private function whereMarket(Builder $query): Builder
    {
        return request('countryLang')
            ? $query->whereJsonContains('country', ['countryCode' => request('countryLang')])
            : $query->lang();
    }

    /**
     * Języki wymagane w aktywnych ofertach wybranego rynku - opcje filtra języka (nazwy w języku strony).
     *
     * @return array<int, array{value: string, name: string}>
     */
    private function marketLanguages(): array
    {
        $locale = app()->getLocale();

        return $this->whereMarket(Project::query())
            ->active()
            ->whereHas('user', fn ($q) => $q->whereNull('user_blocked'))
            ->whereNotNull('langs')
            ->pluck('langs')
            ->flatten(1)
            ->map(fn ($lang) => $lang['name'] ?? null)
            ->filter(fn ($name) => is_array($name) && ! empty($name['value']))
            ->unique('value')
            ->map(fn ($name) => [
                'value' => (string) $name['value'],
                'name' => $name['allLabels'][$locale] ?? $name['label'] ?? $name['value'],
            ])
            ->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)
            ->values()
            ->all();
    }

    public function SingleArticle(Article $article)
    {
        // Szkic wersji językowej widzi tylko admin (podgląd przed publikacją)
        abort_if($article->isVersion() && ! $article->active && ! request()->user()?->hasRole('admin'), 404);

        $article->load(['comments' => function ($query) {
            $query->with(['user', 'replies' => function ($q) {
                $q->with('user', 'replies')
                    ->where('show', true); // tylko widoczne odpowiedzi
            }])
                ->whereNull('parent_id')
                ->where('show', true); // tylko widoczne główne komentarze
        }]);

        // Wszystkie unikalne kategorie
        $categories = Article::active()
            ->lang()
            ->select(
                DB::raw('DISTINCT JSON_UNQUOTE(JSON_EXTRACT(category, "$.value")) as value'),
                DB::raw('JSON_UNQUOTE(JSON_EXTRACT(category, "$.name")) as name')
            )
            ->get();

        // Wszystkie artykuły oprócz aktualnego
        $recentArticles = Article::active()
            ->lang()
            ->where('id', '!=', $article->id)
            ->latest()
            ->get()
            ->map(fn ($a) => new NewestArticleArticlesPageResource($a));

        $sections = [];
        $catIndex = 0;
        $artIndex = 0;

        while ($catIndex < $categories->count() || $artIndex < $recentArticles->count()) {
            $sectionCategories = $categories->slice($catIndex, 4)->values();
            $sectionArticles = $recentArticles->slice($artIndex, 3)->values();

            $sections[] = [
                'categories' => $sectionCategories,
                'articles' => $sectionArticles,
            ];

            $catIndex += 4;
            $artIndex += 3;
        }

        $allOtherArticles = $recentArticles;
        $article->load('user.firm');

        return inertia()->render('Front/SingleArticle', [
            'article' => new FrontArticleResource($article),
            // Linki hreflang do opublikowanych wersji językowych tego samego artykułu
            'alternates' => $this->articleAlternates($article),
            'sidebarSections' => $sections,
            'allOtherArticles' => $allOtherArticles,
        ]);
    }

    /**
     * Wersje językowe artykułu (oryginał i opublikowane tłumaczenia) dla linków hreflang.
     *
     * @return array<int, array{locale: string, url: string}>
     */
    private function articleAlternates(Article $article): array
    {
        $sourceId = $article->source_article_id ?? $article->id;

        $family = Article::active()
            ->where(fn ($q) => $q->where('id', $sourceId)->orWhere('source_article_id', $sourceId))
            ->whereNotNull('locale')
            ->get(['id', 'slug', 'locale']);

        return $family->count() < 2 ? [] : $family
            ->map(fn (Article $item) => ['locale' => $item->locale, 'url' => route('front.articles.single', $item->slug)])
            ->values()
            ->all();
    }

    public function SingleFirm(User $user)
    {
        $user->load(['firm', 'projects' => function ($query) {
            $query->activeLang();
        }, 'projects.user.firm.media', 'projects.externalCompany']);
        $user->loadCount(['changeProducts as is_featured_count' => function ($query) {
            $query->where('product_id', 9)
                ->where('start', '<=', now())
                ->where('end', '>=', now());
        }]);
        $page = Page::where('id', 17)->first(); // Załóżmy ID dla Privacy

        return inertia()->render('Front/SingleFirm', [
            'firm' => new FrontUserResource($user),
            'page' => $page ? new PageResource($page) : null,
            // "Napisz wiadomość" z widoku firmy - zawsze do firmy
            'messenger' => fn () => $user->hasRole('firm')
                ? app(\App\Services\MessengerService::class)->contactStateFor(request()->user(), $user)
                : null,
        ]);
    }

    /**
     * Stan przycisku "Napisz wiadomość" na stronie oferty (oferta z cache - pobieramy świeży model).
     */
    private function messengerContact($project): ?array
    {
        $project = $project instanceof Project ? $project : Project::find($project['id'] ?? null);
        $messenger = app(\App\Services\MessengerService::class);
        $employer = $project ? $messenger->employerForProject($project) : null;

        return $employer ? $messenger->contactStateFor(request()->user(), $employer, $project) : null;
    }

    public function trackClick(Request $request, Firm $firm): \Illuminate\Http\JsonResponse
    {
        $request->validate([
            'type' => 'required|in:phone,email',
        ]);

        $ip = $request->ip();
        $type = $request->input('type');

        $key = 'track-click:'.$firm->id.':'.$type.':'.$ip;

        if (RateLimiter::tooManyAttempts($key, 1)) {
            return response()->json(['message' => 'Too many requests'], 429);
        }

        RateLimiter::hit($key, 3600); // 1 hour limit per IP and type

        $firm->clicks()->create([
            'type' => $type,
            'ip_address' => $ip,
        ]);

        return response()->json(['success' => true]);
    }

    public function SingleProject(Project $project, Request $request)
    {
        $cacheKey = "project_single_{$project->id}_".app()->getLocale();

        $project = \Illuminate\Support\Facades\Cache::remember($cacheKey, now()->addMinutes(60), function () use ($project) {
            $fullProject = Project::query()
                ->with(['user', 'education', 'detailprojects', 'externalCompany'])
                ->active()
                ->findOrFail($project->id);

            $fullProject->is_featured = $fullProject->user->changeProducts()
                ->where('product_id', 9)
                ->where('start', '<=', now())
                ->where('end', '>=', now())
                ->exists();

            return $fullProject;
        });

        // Zliczanie odwiedzin - 1 inkrementacja na IP na 24h
        $key = 'project-view:'.$project->id.':'.$request->ip();

        $executed = RateLimiter::attempt(
            $key,
            $maxAttempts = 1,
            function () use ($project) {
                $project->increment('views_count');
            },
            $decaySeconds = 60 * 60 * 24 // 24 godziny
        );

        $image = $project->image_generator ?: asset('storage/generator/universal.png');
        $page = Page::where('id', 8)->first(); // Załóżmy ID dla Privacy
        // Fetch similar projects (from same country of publication)
        $countryIds = $project->getCountryIds();

        $similarProjects = [];

        if (! empty($countryIds)) {
            $projects = Project::query()
                ->with(['user', 'education', 'detailprojects', 'externalCompany'])
                ->active()
                ->where(function ($query) use ($countryIds) {
                    foreach ($countryIds as $id) {
                        $query->orWhereJsonContains('country', ['value' => $id]);
                    }
                })
                ->limit(11)
                ->get();

            // Mark featured status for similar projects
            foreach ($projects as $similar) {
                $similar->is_featured = $similar->user->changeProducts()
                    ->where('product_id', 9)
                    ->where('start', '<=', now())
                    ->where('end', '>=', now())
                    ->exists();
            }

            // Filtrowanie aktualnego projektu
            $similarProjects = $projects
                ->where('id', '!=', $project->id)
                ->take(10)
                ->values();
        }

        return inertia()->render('Front/SingleProject', [
            'project' => $project,
            'similarProjects' => $similarProjects,
            'image' => $image,
            'page' => $page ? new PageResource($page) : null,
            // "Napisz wiadomość": oferta rekrutera - do rekrutera, oferta firmy - do firmy
            'messenger' => fn () => $this->messengerContact($project),
        ]);
    }

    public function Contact()
    {
        $page = Page::where('id', 5)->first(); // Załóżmy ID dla Privacy
        $supportAgreements = \App\Models\Agreement::where('type', 'contact_form')
            ->where('is_active', true)
            ->whereNull('parent_id')
            ->with('children')
            ->get(['id', 'title', 'description', 'help_text', 'is_required']);

        return inertia()->render('Front/Contact', [
            'page' => $page ? new PageResource($page) : null,
            'supportAgreements' => $supportAgreements,
        ]);
    }

    public function ContactSend(Request $request)
    {
        // WALIDACJA
        $validated = $request->validate([
            'email' => 'required|email|max:255',
            'subject' => 'required|string|max:255',
            'message' => 'required|string|max:500',
            'agreements' => [
                'nullable',
                'array',
                function ($attribute, $value, $fail) {
                    $requiredIds = \App\Models\Agreement::where('type', 'contact_form')
                        ->where('is_active', true)
                        ->where('is_required', true)
                        ->pluck('id')
                        ->toArray();

                    foreach ($requiredIds as $id) {
                        if (! is_array($value) || ! in_array($id, $value)) {
                            $fail(trans('translate.agreements_required_all'));

                            return;
                        }
                    }
                },
            ],
            'captcha' => [
                'required',
                function ($attribute, $value, $fail) {
                    $captcha = session('captcha_text', '');
                    if (! hash_equals($captcha, $value)) {
                        $fail('Niepoprawny kod CAPTCHA.');
                    }
                },
            ],
        ], [], [
            'agreements' => 'zgody',
            'captcha' => 'kod CAPTCHA',
            'email' => 'adres e-mail',
            'subject' => 'temat',
            'message' => 'wiadomość',
        ]);

        // SPRAWDZENIE BLOKAD (IP i Email)
        $isBlocked = IpEmailBlock::where(function ($query) use ($request, $validated) {
            $query->where('value', $request->ip())->where('type', 'ip')
                ->orWhere('value', strtolower($validated['email']))->where('type', 'email');
        })->exists();

        if ($isBlocked) {
            throw ValidationException::withMessages([
                'agreements' => trans('translate.blocked_message'),
            ]);
        }

        // LIMITER: po IP i email
        $ipKey = 'contact-form:ip:'.$request->ip();
        $emailKey = 'contact-form:email:'.strtolower($validated['email']);

        if (RateLimiter::tooManyAttempts($ipKey, 1) || RateLimiter::tooManyAttempts($emailKey, 1)) {
            $secondsIp = RateLimiter::availableIn($ipKey);
            $secondsEmail = RateLimiter::availableIn($emailKey);
            $seconds = max($secondsIp, $secondsEmail);
            throw ValidationException::withMessages([
                'captcha' => "Możesz wysłać tylko 1 wiadomość na godzinę. Spróbuj ponownie za {$seconds} sekund.",
            ]);
        }

        // HIT LIMITER
        RateLimiter::hit($ipKey, 3600);
        RateLimiter::hit($emailKey, 3600);

        // WYSYŁKA MAILA
        Mail::to(Config::get('mail.ContactEmail'))->send(new ContactFormMarkdownMail($validated['email'], $validated['subject'], $validated['message']));

        // Dopiero po pomyślnym wysłaniu resetujemy CAPTCHA
        session()->forget('captcha_text');

        return back();
    }

    public function Privacy()
    {
        $page = Page::where('id', 3)->first(); // Załóżmy ID dla Privacy

        return inertia()->render('Front/Privacy', [
            'page' => $page ? new PageResource($page) : null,
            'langs' => config('langsShorts'),
        ]);
    }

    public function Price()
    {

        $products = \App\Models\Product::where('product_type', 'Points')
            ->where('active', true)
            ->orderBy('points', 'asc')
            ->get();
        $page = Page::findOrFail(11);

        return inertia('Front/Price', [
            'products' => $products,
            'page' => $page ? new PageResource($page) : null,
        ]);
    }

    public function Terms()
    {
        $page = Page::where('id', 2)->first(); // Załóżmy ID dla Terms

        return inertia()->render('Front/Terms', [
            'page' => $page ? new PageResource($page) : null,
            'langs' => config('langsShorts'),
        ]);
    }

    public function Owner()
    {
        $page = Page::where('id', 18)->first(); // Załóżmy ID dla Terms

        return inertia()->render('Front/Owner', [
            'page' => $page ? new PageResource($page) : null,
            'langs' => config('langsShorts'),
        ]);
    }

    public function OwnerSend(ReportIllegalContentRequest $request)
    {
        $validated = $request->validated();

        // LIMITER
        $ipKey = 'report-illegal-content:ip:'.$request->ip();
        if (RateLimiter::tooManyAttempts($ipKey, 3)) {
            session()->flash('flash.banner', __('translate.validation.rate_limit'));
            session()->flash('flash.bannerStyle', 'danger');
            throw ValidationException::withMessages([
                'email' => __('translate.validation.rate_limit'),
            ]);
        }
        RateLimiter::hit($ipKey, 3600);

        Mail::to('dsa@work4you.global')->send(new ReportIllegalContentMail($validated));

        session()->flash('flash.banner', __('illegalForm.success_message'));
        session()->flash('flash.bannerStyle', 'success');

        return back();
    }

    public function Firms()
    {
        $banners = BannerResource::collection(Banner::withActiveBanner()->get());
        $query = User::role('firm')
            ->whereNull('user_blocked')
            ->where(function ($q) {
                $q->whereNotNull('profile_photo_path')
                    ->orWhereHas('firm', fn ($f) => $f->where('is_verified_by_admin', true));
            })
            ->withCompletedFirm()
            ->with(['firm' => function ($query) {
                $query->select('id', 'user_id', 'nip', 'regon', 'street', 'city', 'postal', 'country', 'description', 'www',
                    'count_workers', 'video', 'opinion_google', 'opinion_facebook', 'opinion_trust', 'points', 'countryJson');
            }])->withCount(['changeProducts as is_featured_count' => function ($query) {
                $query->where('product_id', 9)
                    ->where('start', '<=', now())
                    ->where('end', '>=', now());
            }])
            ->orderBy('name', 'asc');

        // Filtrowanie po kraju
        if (request('country')) {
            $countryId = request('country');
            $query->whereHas('firm', function ($q) use ($countryId) {
                $q->whereJsonContains('countryJson', ['value' => (int) $countryId]);
            });
        }

        // Filtrowanie po nazwie
        if (request('name')) {
            $name = request('name');
            $query->where('name', 'like', '%'.$name.'%');
        }

        $firms = $query->paginate(12)->withQueryString();

        // Używamy Resource dla danych w paginacji
        $firms->setCollection(
            $firms->getCollection()->map(function ($user) {
                return (new FrontUserResource($user))->resolve();
            })
        );

        $featuresRaw = User::featured()
            ->whereNull('user_blocked')
            ->where(function ($q) {
                $q->whereNotNull('profile_photo_path')
                    ->orWhereHas('firm', fn ($f) => $f->where('is_verified_by_admin', true));
            })
            ->withCompletedFirm()
            ->with(['firm' => function ($query) {
                $query->select('id', 'user_id', 'nip', 'regon', 'street', 'city', 'postal', 'country', 'description', 'www',
                    'count_workers', 'video', 'opinion_google', 'opinion_facebook', 'opinion_trust', 'points', 'countryJson');
            }])
            ->orderBy('name', 'asc')
            ->get();

        $featuresRaw->loadCount(['changeProducts as is_featured_count' => function ($query) {
            $query->where('product_id', 9)
                ->where('start', '<=', now())
                ->where('end', '>=', now());
        }]);

        $features = $featuresRaw->map(function ($user) {
            return (new FrontUserResource($user))->resolve();
        });

        $countries = (new Helper)->makeCountriesToSelectHasFirms();
        $page = Page::findOrFail(7);

        return inertia()->render('Front/Firms', [
            'banners' => $banners,
            'firms' => $firms,
            'countries' => $countries,
            'features' => $features,
            'page' => $page ? new PageResource($page) : null,
        ]);
    }

    public function applyView(DictionaryService $dictionaryService, Project $project)
    {
        if (auth()->check() && ! auth()->user()->hasRole('worker')) {
            session()->flash('flash.banner', __('translate.applyViewBlocked'));
            session()->flash('flash.bannerStyle', 'danger');

            return to_route('front.projects.single', $project);
        }

        $project->load(['questions' => function ($query) {
            $query->whereNotNull('accepted');
        }]);

        if (auth()->check() && auth()->user()->hasRole('worker')) {
            if (CvClassic::where('worker_id', auth()->id())->where('project_id', $project->id)->exists()) {
                $project->load([
                    'cvClassics' => function ($query) use ($project) {
                        $query->where('worker_id', auth()->id())
                            ->where('project_id', $project->id);
                    }, 'cvClassics.media' => function ($query) {
                        $query->where('collection_name', 'aplications_cvClassic_photo');
                    },
                ]);
            }
        }
        if (auth()->check() && auth()->user()->hasRole('worker')) {
            $agreements = Agreement::where('type', 'app_logged_in')
                ->where('is_active', true)
                ->whereNull('parent_id')
                ->with(['children' => function ($query) {
                    $query->select('id', 'title', 'description', 'parent_id', 'is_required', 'help_text');
                }])
                ->get(['id', 'title', 'description', 'is_required', 'help_text']);
        } else {
            $agreements = Agreement::where('type', 'app_not_logged_in')
                ->where('is_active', true)
                ->whereNull('parent_id')
                ->with(['children' => function ($query) {
                    $query->select('id', 'title', 'description', 'parent_id', 'is_required', 'help_text');
                }])
                ->get(['id', 'title', 'description', 'is_required', 'help_text']);
        }
        $professionCv = $project->categorySub['value'];

        // Załaduj dane firmy powiązaną z projektem do propsów Inertia
        $project->load(['externalCompany', 'user.firm', 'recruit']);

        if (auth()->check() && auth()->user()->hasRole('worker')) {
            $existsCv = Aplication::where('aplication_user_id', auth()->id())->whereNotNull('pathCv')->whereHas('project', function ($query) use ($professionCv) {
                $query->whereJsonContains('categorySub->value', $professionCv);
            })->first();
        }

        return inertia()->render('Front/Apply', [
            'project' => $project,
            'agreements' => $agreements,
            'levelEducations' => $dictionaryService->getLevelEducations(),
            'langLevels' => $dictionaryService->getLangLevels(),
            'professionCv' => $existsCv ?? null,
            'newsletterAgreements' => \App\Models\Agreement::where('type', 'newsletter')->where('is_active', true)->whereNull('parent_id')->with('children')->get(['id', 'title', 'description', 'help_text', 'is_required']),
        ]);
    }

    public function nextStep(AplicationRequest $request, Project $project)
    {
        // SPRAWDZENIE BLOKAD (IP i Email)
        $isBlocked = IpEmailBlock::where(function ($query) use ($request) {
            $query->where('value', $request->ip())->where('type', 'ip')
                ->orWhere('value', strtolower($request->aplicationData()['email'] ?? ''))->where('type', 'email');
        })->exists();

        if ($isBlocked) {
            throw ValidationException::withMessages([
                'agreements' => trans('translate.application_blocked_message'),
            ]);
        }

        return to_route('front.projects.applyView', $project);
    }

    public function makeAplication(AplicationRequest $request, Project $project)
    {
        // SPRAWDZENIE BLOKAD (IP i Email)
        $isBlocked = IpEmailBlock::where(function ($query) use ($request) {
            $query->where('value', $request->ip())->where('type', 'ip')
                ->orWhere('value', strtolower($request->aplicationData()['email'] ?? ''))->where('type', 'email');
        })->exists();

        if ($isBlocked) {
            throw ValidationException::withMessages([
                'agreements' => trans('translate.application_blocked_message'),
            ]);
        }

        $user = $request->user();
        $key = 'make-aplication:'.$project->id.'-'.($user?->id ?? $request->ip());

        $executed = RateLimiter::attempt(
            $key,
            $maxAttempts = 1,
            function () use ($request, $project) {
                if (isset($request->aplicationData()['isSelected'])) {
                    $pathExist = Aplication::where('id', $request->aplicationData()['isSelected'])->pluck('pathCv')->first();
                }

                $aplication = Aplication::create([
                    'user_id' => $project->user_id,
                    'recruiter_id' => $project->recruiter_id,
                    'project_id' => $project->id,
                    'pathCv' => $pathExist ?? null,
                    'name' => $request->aplicationData()['name'],
                    'surname' => $request->aplicationData()['surname'],
                    'phone' => $request->aplicationData()['phone'],
                    'email' => $request->aplicationData()['email'],
                    'aplication_user_id' => auth()->check() && auth()->user()->hasRole('worker') ? auth()->user()->id : null,
                ]);

                if (is_array($request->aplicationData()['files']) && count($request->aplicationData()['files']) && $aplication) {
                    $temporaryFiles = TemporaryFile::whereIn('folder', $request->aplicationData()['files'])->get();
                    if ($temporaryFiles->count()) {
                        foreach ($temporaryFiles as $file) {
                            $aplication->addMedia(storage_path('app/public/temps/'.$file->folder.'/'.$file->filename))
                                ->toMediaCollection('aplications_media');
                            rmdir(storage_path('app/public/temps/'.$file->folder));
                            $file->delete();
                        }
                    }
                }
                if (isset($request->aplicationData()['cvStandardType']) && $request->aplicationData()['cvStandardType'] == 1 && $request->aplicationData()['cv'] == 1) {
                    //CV file
                    if (is_array($request->aplicationData()['cvFile']) && count($request->aplicationData()['cvFile']) && $aplication) {
                        $temporaryFiles = TemporaryFile::whereIn('folder', $request->aplicationData()['cvFile'])->get();
                        if ($temporaryFiles->count()) {
                            foreach ($temporaryFiles as $file) {
                                $aplication->addMedia(storage_path('app/public/temps/'.$file->folder.'/'.$file->filename))
                                    ->toMediaCollection('aplications_cvFile');
                                rmdir(storage_path('app/public/temps/'.$file->folder));
                                $file->delete();
                            }
                        }
                    }
                }
                if (isset($request->aplicationData()['cvStandardType']) && $request->aplicationData()['cvStandardType'] == 2 && $request->aplicationData()['cv'] == 1) {
                    //CV generator
                    $cvClassic = CvClassic::firstOrNew(
                        ['worker_id' => auth()->id(), 'project_id' => $project->id]
                    );
                    $cvClassic->fill([
                        'aplication_id' => $aplication->id,
                        'birthday' => $request->aplicationData()['birthday'],
                        'city' => $request->aplicationData()['city'],
                        'postal' => $request->aplicationData()['postal'],
                        'cvStandardType' => $request->aplicationData()['cvStandardType'],
                        'experiences' => $request->aplicationData()['experiences'],
                        'educations' => $request->aplicationData()['educations'],
                        'courses' => $request->aplicationData()['courses'],
                        'langs' => $request->aplicationData()['langs'],
                        'skills' => $request->aplicationData()['skills'],
                    ]);
                    $cvClassic->save();
                    if (isset($request->aplicationData()['photo']) && is_array($request->aplicationData()['photo']) && count($request->aplicationData()['photo']) && $cvClassic) {
                        $array = array_filter($request->aplicationData()['photo'], fn ($item) => ! (is_array($item) && array_key_exists('source', $item)));
                        $array = array_values($array);
                        $temporaryFiles = TemporaryFile::whereIn('folder', $array)->get();
                        if ($temporaryFiles->count()) {
                            foreach ($temporaryFiles as $file) {
                                $cvClassic->addMedia(storage_path('app/public/temps/'.$file->folder.'/'.$file->filename))
                                    ->toMediaCollection('aplications_cvClassic_photo');
                                rmdir(storage_path('app/public/temps/'.$file->folder));
                                $file->delete();
                            }
                        }
                    }
                    if ($request->aplicationData()['templateCv'] && $request->aplicationData()['cv'] == 1 && ! $request->aplicationData()['isSelected']) {
                        $previousLocale = App::getLocale();
                        $this->changeLangToGenerate(request()->get('cvLang'));

                        $viewName = "cvTemplates.{$request->aplicationData()['templateCv']}";
                        if (! View::exists($viewName)) {
                            abort(404, 'Szablon PDF nie istnieje.');
                        }
                        $media = $cvClassic->getFirstMedia('aplications_cvClassic_photo');
                        $imageUrl = $media
                            ? $media->getPath()
                            : public_path('storage/cv/'.$request->aplicationData()['templateCv'].'/custom-avatar.png');

                        $pdf = Pdf::loadView($viewName, ['data' => request()->all(), 'image' => $imageUrl]);
                        $fileName = 'cv_'.time().'.pdf';
                        $filePath = 'pdf/'.$fileName;
                        Storage::disk('public')->put($filePath, $pdf->output());
                        $aplication->update([
                            'pathCv' => isset($filePath) ? Storage::url($filePath) : null,
                        ]);
                        App::setLocale($previousLocale);

                    }
                }
                session()->forget('captcha_text');

                $cvUploadId = $request->aplicationData()['cv_upload_id'] ?? $request->input('cv_upload_id');
                $cvType = $request->aplicationData()['cv'] ?? $request->input('cv');

                AplicationMakeEvent::dispatch($aplication, auth()->user(), $cvType, $cvUploadId);
            },
            $decaySeconds = 60 * 60 * 24
        );

        if (! $executed) {
            throw ValidationException::withMessages([
                'application' => [__('CvRate')],
            ]);
        }
        session()->flash('flash.banner', __('translate.makeAplication'));
        session()->flash('flash.bannerStyle', 'success');

        return to_route('front.projects.single', $project);
    }

    private function changeLangToGenerate($cvLang)
    {
        $lang = $cvLang;
        if (is_array($lang)) {
            $lang = isset($lang[0]) ? $lang[0]['value'] : $lang['value'];
        }
        $unsupportedLanguages = ['am', 'ps', 'bn', 'dz', 'zh', 'ka', 'ja', 'km', 'ko', 'dv', 'th'];

        if (in_array($lang, $unsupportedLanguages)) {
            $lang = 'en';
        }
        App::setLocale($lang);
    }

    public function generateCaptcha()
    {
        $captchaText = Str::random(6);
        session(['captcha_text' => $captchaText]);

        return response()->json(['captchaText' => $captchaText]);
    }

    public function getChildsCategoryWitoutDetail(DictionaryService $dictionaryService)
    {
        return $dictionaryService->getCategoriesWithoutDetail();
    }

    public function getCategorySub($categoryId)
    {
        return Cache::remember('category_sub_'.$categoryId.'_'.app()->getLocale(), 3600, function () use ($categoryId) {
            $categorySubs = Project::active()
                ->get()
                ->map(function ($item) {
                    return [
                        'categorySub' => is_string($item->categorySub)
                            ? json_decode($item->categorySub, true)
                            : $item->categorySub,
                        'category' => is_string($item->category)
                            ? json_decode($item->category, true)
                            : $item->category,
                    ];
                })
                ->filter(fn ($item) => isset($item['category']['value']) && $item['category']['value'] == $categoryId)
                ->pluck('categorySub')
                ->filter()
                ->unique('value')
                ->values()
                ->map(fn ($cat) => [
                    'name' => $cat['allTranslations']['title'][app()->getLocale()] ?? $cat['name'],
                    'value' => $cat['value'],
                    'allTranslations' => $cat['allTranslations']['title'],
                ])
                ->toArray();

            return response()->json($categorySubs);
        });
    }

    public function getProfessions($categorySubId)
    {
        return Cache::remember('professions_'.$categorySubId.'_'.app()->getLocale(), 3600, function () use ($categorySubId) {
            $professions = Project::active()
                ->get()
                ->map(function ($item) {
                    return [
                        'profession' => is_string($item->profession)
                            ? json_decode($item->profession, true)
                            : $item->profession,
                        'categorySub' => is_string($item->categorySub)
                            ? json_decode($item->categorySub, true)
                            : $item->categorySub,
                    ];
                })
                ->filter(fn ($item) => isset($item['categorySub']['value']) && $item['categorySub']['value'] == $categorySubId)
                ->pluck('profession')
                ->filter()
                ->unique('value')
                ->values()
                ->map(fn ($prof) => [
                    'name' => $prof['allTranslations']['title'][app()->getLocale()] ?? $prof['name'],
                    'value' => $prof['value'],
                    'allTranslations' => $prof['allTranslations']['title'],
                ])
                ->toArray();

            return response()->json($professions);
        });
    }

    public function getPositions($professionId)
    {
        return Cache::remember('positions_'.$professionId.'_'.app()->getLocale(), 3600, function () use ($professionId) {
            $positions = Project::active()
                ->get()
                ->map(function ($item) {
                    return [
                        'position' => is_string($item->position)
                            ? json_decode($item->position, true)
                            : $item->position,
                        'profession' => is_string($item->profession)
                            ? json_decode($item->profession, true)
                            : $item->profession,
                    ];
                })
                ->filter(fn ($item) => isset($item['profession']['value']) && $item['profession']['value'] == $professionId)
                ->pluck('position')
                ->filter()
                ->unique('value')
                ->values()
                ->map(fn ($pos) => [
                    'name' => $pos['allTranslations']['title'][app()->getLocale()] ?? $pos['name'],
                    'value' => $pos['value'],
                    'allTranslations' => $pos['allTranslations']['title'],
                ])
                ->toArray();

            return response()->json($positions);
        });
    }

    public function generatePdf($templateId)
    {
        $previousLocale = App::getLocale();
        $this->changeLangToGenerate(request()->get('cvLang'));
        $viewName = "cvTemplates.{$templateId}";
        if (! View::exists($viewName)) {
            abort(404, 'Szablon PDF nie istnieje.');
        }
        $cvClassic = CvClassic::where('worker_id', auth()->user()->id)->first();
        $imageUrl = null;

        if (request()->has('photo') && ! empty(request()->get('photo'))) {
            $photoData = request()->get('photo');
            $folder = is_array($photoData) ? ($photoData[0] ?? null) : $photoData;

            if ($folder) {
                $temporaryFile = TemporaryFile::where('folder', $folder)->first();
                if ($temporaryFile) {
                    $path = public_path('storage/temps/'.$folder.'/'.$temporaryFile->filename);
                    if (file_exists($path)) {
                        $imageUrl = $path;
                    }
                }
            }
        }

        if (! $imageUrl) {
            if ($cvClassic) {
                $media = $cvClassic->getFirstMedia('aplications_cvClassic_photo');
                $imageUrl = $media
                    ? $media->getPath()
                    : public_path('storage/cv/'.$templateId.'/custom-avatar.png');
            } else {
                $imageUrl = public_path('storage/cv/'.$templateId.'/custom-avatar.png');
            }
        }
        $pdf = Pdf::loadView($viewName, ['data' => request()->all(), 'image' => $imageUrl]);
        $fileName = 'cv_'.time().'.pdf';
        $filePath = 'pdfGenerateTemporary/'.$fileName;
        Storage::disk('public')->put($filePath, $pdf->output());
        // Zapamiętujemy plik w sesji - deletePdf usunie tylko pliki wygenerowane w tej sesji
        session()->push('generated_pdfs', $filePath);
        $url = Storage::url($filePath); // Generuje URL publiczny
        App::setLocale($previousLocale);

        return response()->json([
            'message' => 'Plik PDF został zapisany!',
            'url' => $url, // Zwróć URL do pliku
            'deleteUrl' => $filePath, // Zwróć URL do usunięcia pliku
        ]);

    }

    public function deletePdf()
    {
        $filePath = (string) request()->get('file');
        if ($filePath) {
            $generated = session('generated_pdfs', []);
            abort_unless(
                in_array($filePath, $generated, true) && preg_match('#^pdfGenerateTemporary/cv_\d+\.pdf$#', $filePath),
                403
            );

            if (Storage::disk('public')->exists($filePath)) {
                Storage::disk('public')->delete($filePath);
            }
            session()->put('generated_pdfs', array_values(array_diff($generated, [$filePath])));

            return response()->json(['message' => 'Plik został usunięty.']);
        }
    }

    public function aboutView()
    {
        $page = Page::findOrFail(14);

        return inertia()->render('Front/About',
            [
                'page' => $page ? new PageResource($page) : null,
            ]
        );
    }

    public function ReadMore()
    {
        $page = Page::where('id', 13)->first(); // Załóżmy ID dla Privacy

        return inertia()->render('Front/ReadMore',
            [
                'page' => $page ? new PageResource($page) : null,
            ]
        );
    }

    public function Partners(DictionaryService $dictionaryService)
    {
        $partners = Partner::where('active', true)
            ->orderBy('id')
            ->get()
            ->map(function ($partner) {
                return [
                    'id' => $partner->id,
                    'name' => $partner->name,
                    'link' => $partner->link,
                    'logo' => $partner->getFirstMediaUrl('partner_logo'),  // ⬅️ logo
                ];
            });
        $categories = FoundationCategory::query()
            ->whereNull('parent_id')
            ->orderBy('id')
            ->get()
            ->map(function ($cat) {
                return [
                    'id' => $cat->id,
                    'label' => $cat->getTranslation('name', app()->getLocale()),
                ];
            });

        $foundations = Foundation::where('active', true)
            ->orderBy('id')
            ->get()
            ->map(function ($f) {
                return [
                    'id' => $f->id,
                    'name' => $f->name,
                    'slug' => $f->slug,
                    'country' => $f->country,
                    'category' => $f->category?->allTranslations['name'][app()->getLocale()] ?? null,
                    'categoryId' => $f->category_id['value'] ?? null,
                    'logo' => $f->getFirstMediaUrl('foundation_logo'),  // ⬅️ logo
                    'address_country' => $f->address_country,
                    'coords' => [$f->longitude, $f->latitude],  // [lng, lat]
                ];
            });
        $countries = (new Helper)->makeCountriesToSelect();
        $foundationsCount = Foundation::where('active', true)->count();

        $page = Page::findOrFail(10);

        $categoriesToSend = $dictionaryService->getFoundationCategories();
        $countriesToSend = $dictionaryService->getCountries(app()->getLocale());

        return inertia()->render('Front/Partners', [
            'partners' => $partners,
            'categories' => $categories,
            'page' => $page ? new PageResource($page) : null,
            'foundations' => $foundations,
            'countries' => $countries,
            'categoriesToSend' => $categoriesToSend,
            'countriesToSend' => $countriesToSend,
            'foundationsCount' => $foundationsCount,
        ]);
    }

    public function Foundation(Foundation $foundation)
    {
        $data = [
            'id' => $foundation->id,
            'slug' => $foundation->slug,
            'name' => $foundation->name,
            'country' => $foundation->country,
            'category' => $foundation->category?->allTranslations['name'][app()->getLocale()] ?? null,
            'categoryId' => $foundation->category_id['value'] ?? null,

            // logo
            'logo' => $foundation->getFirstMediaUrl('foundation_logo'),

            // kraj jako pełny obiekt (dla frontu!)
            'address_country' => $foundation->address_country,
            'address_street' => $foundation->address_street,
            'address_city' => $foundation->address_city,
            'address_postcode' => $foundation->address_postcode,

            // socials
            'facebook_url' => $foundation->facebook_url,
            'instagram_url' => $foundation->instagram_url,
            'linkedin_url' => $foundation->linkedin_url,
            'x_url' => $foundation->x_url,
            'tiktok_url' => $foundation->tiktok_url,

            // centrum mapy
            'coords' => [
                $foundation->longitude,
                $foundation->latitude,
            ],

            // dane kontaktowe
            'year_of_foundation' => $foundation->year_of_foundation,
            'worker_count' => $foundation->worker_count,
            'benefit_organization' => $foundation->benefit_organization,
            'phone' => $foundation->phone,
            'email' => $foundation->email,
            'www' => $foundation->www,
            'description' => $foundation->description,

            // banner jeśli masz
            'banner' => $foundation->getFirstMediaUrl('foundation_banner') ?? null,
        ];

        $page = Page::findOrFail(15);

        return inertia()->render('Front/Foundation', [
            'foundation' => $data,
            'page' => $page ? new PageResource($page) : null,
            'newsletterAgreements' => \App\Models\Agreement::where('type', 'newsletter')->where('is_active', true)->whereNull('parent_id')->with('children')->get(['id', 'title', 'description', 'help_text', 'is_required']),
        ]);
    }

    public function searchPositions(Request $request, DictionaryService $dictionaryService)
    {
        return $dictionaryService->searchPositions(
            $request->input('query'),
            $request->boolean('activeOnly', false)
        );
    }

    public function Landing(): \Inertia\Response
    {
        return inertia()->render('Front/Landing', [
            'canLogin' => Route::has('login'),
            'canRegister' => Route::has('register'),
        ]);
    }

    public function Sold(): \Inertia\Response
    {
        return inertia()->render('Front/Sold', [
            'canLogin' => Route::has('login'),
            'canRegister' => Route::has('register'),
        ]);
    }

    public function Charity(): \Inertia\Response
    {
        return inertia()->render('Front/Charity', [
            'canLogin' => Route::has('login'),
            'canRegister' => Route::has('register'),
        ]);
    }

    public function getChildsCategory($parent): \Illuminate\Http\Resources\Json\AnonymousResourceCollection
    {
        return MultiselectResource::collection(FoundationCategory::where('parent_id', $parent)->get());
    }

    public function storeFoundation(StoreFoundationRequest $request, DictionaryService $dictionaryService): \Illuminate\Http\RedirectResponse
    {
        $ipKey = 'store-foundation:ip:'.$request->ip();

        if (RateLimiter::tooManyAttempts($ipKey, 1)) {
            $seconds = RateLimiter::availableIn($ipKey);
            session()->flash('flash.banner', trans('translate.foundation_rate_limit'));
            session()->flash('flash.bannerStyle', 'danger');
            throw ValidationException::withMessages([
                'name' => trans('translate.foundation_rate_limit'),
            ]);
        }

        RateLimiter::hit($ipKey, 3600);

        $data = $request->validated();

        $foundation = Foundation::create([
            'name' => $data['name'],
            'www' => $data['www'] ?? null,
            'facebook_url' => $data['facebook_url'] ?? null,
            'instagram_url' => $data['instagram_url'] ?? null,
            'linkedin_url' => $data['linkedin_url'] ?? null,
            'x_url' => $data['x_url'] ?? null,
            'tiktok_url' => $data['tiktok_url'] ?? null,
            'phone' => $data['phone'] ?? null,
            'email' => $data['email'] ?? null,
            'description' => $data['description'] ?? null,

            'address_street' => $data['address_street'] ?? null,
            'address_city' => $data['address_city'] ?? null,
            'address_country' => $data['address_country'] ?? null,
            'address_postcode' => $data['address_postcode'] ?? null,
            'country' => $data['country'] ?? null,

            'category_id' => $data['category_id'] ?? null,
            'subcategory_id' => $data['subcategory_id'] ?? null,

            'year_of_foundation' => $data['year_of_foundation'] ?? null,
            'worker_count' => $data['worker_count'] ?? null,
            'benefit_organization' => $data['benefit_organization'] ?? false,

            'latitude' => $data['latitude'],
            'longitude' => $data['longitude'],

            'iban' => $data['iban'],
            'swift' => $data['swift'],
            'krs' => $data['krs'],

            'active' => false, // Zawsze nieaktywna przy zgłoszeniu przez front
        ]);

        if ($request->photo) {
            $folders = $request->photo;
            $temporaryFiles = TemporaryFile::whereIn('folder', $folders)->get();
            foreach ($temporaryFiles as $file) {
                $foundation->addMedia(storage_path('app/public/temps/'.$file->folder.'/'.$file->filename))->toMediaCollection('foundation_logo');
                Storage::disk('public')->deleteDirectory('temps/'.$file->folder);
                $file->delete();
            }
        }
        if ($request->banner) {
            $folders = $request->banner;
            $temporaryFiles = TemporaryFile::whereIn('folder', $folders)->get();
            foreach ($temporaryFiles as $file) {
                $foundation->addMedia(storage_path('app/public/temps/'.$file->folder.'/'.$file->filename))->toMediaCollection('foundation_banner');
                Storage::disk('public')->deleteDirectory('temps/'.$file->folder);
                $file->delete();
            }
        }

        $dictionaryService->clearFoundationCategories();

        return back()->with('flash.banner', __('translate.success_foundation_report'));
    }
}
