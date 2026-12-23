<?php

namespace App\Services;

use App\Models\Category;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Stanowiska bez własnych czynności (obowiązków) i miejsca, w których są używane. Tylko odczyt.
 *
 * Stanowisko = kategoria bez podkategorii. Formularz oferty bierze czynności stanowiska, a gdy ich nie ma -
 * czynności zawodu nadrzędnego. Stąd dwa statusy: "Z ZAWODU" (oferta działa) i "BRAK" (nie da się jej opublikować).
 */
class PositionsWithoutDutiesService
{
    public const STATUS_MISSING = 'BRAK';

    public const STATUS_INHERITED = 'Z ZAWODU';

    /**
     * Drzewo: branża (0) > podbranża (1) > zawód (2) > stanowisko (3). Tylko stanowisko pod zawodem dziedziczy.
     */
    public const PROFESSION_DEPTH = 2;

    public function countPositions(): int
    {
        return Category::whereDoesntHave('children')->count();
    }

    /**
     * @return Collection<int, array{id: int, parent_id: ?int, title: string, path: string, depth: int, status: string, offer_ids: int[], active_offer_ids: int[], tags: int, evidence: int}>
     */
    public function positions(): Collection
    {
        $categories = Category::query()->toBase()->get(['id', 'name', 'title', 'parent_id'])->keyBy('id');
        $parentIds = $categories->pluck('parent_id')->filter()->flip();
        $withDuties = DB::table('category_detailproject')->distinct()->pluck('category_id')->flip();

        $offers = $this->offerIds();
        $tags = DB::table('candidate_tag')->whereNotNull('category_id')
            ->groupBy('category_id')->selectRaw('category_id, count(*) as total')->pluck('total', 'category_id');
        $evidence = $this->countEvidence();

        return $categories
            ->reject(fn ($category) => $parentIds->has($category->id) || $withDuties->has($category->id))
            ->map(function ($category) use ($categories, $withDuties, $offers, $tags, $evidence) {
                $ancestors = $this->ancestors($category, $categories);
                $depth = count($ancestors);
                $inherits = $depth === self::PROFESSION_DEPTH + 1 && $withDuties->has($category->parent_id);

                return [
                    'id' => $category->id,
                    'parent_id' => $category->parent_id,
                    'title' => $this->title($category),
                    'path' => implode(' > ', array_map(fn ($ancestor) => $this->title($ancestor), $ancestors)),
                    'depth' => $depth,
                    'status' => $inherits ? self::STATUS_INHERITED : self::STATUS_MISSING,
                    'offer_ids' => $offers['all'][$category->id] ?? [],
                    'active_offer_ids' => $offers['active'][$category->id] ?? [],
                    'tags' => (int) ($tags[$category->id] ?? 0),
                    'evidence' => $evidence[$category->id] ?? 0,
                ];
            })
            // Najpierw BRAK (blokują publikację oferty), dalej wg miejsca w drzewie
            ->sortBy([['status', 'asc'], ['path', 'asc'], ['title', 'asc'], ['id', 'asc']])
            ->values();
    }

    /**
     * Od korzenia do bezpośredniego rodzica.
     */
    private function ancestors(object $category, Collection $categories): array
    {
        $ancestors = [];
        $parent = $categories->get($category->parent_id);

        // Warunek na powtórzenie chroni przed pętlą, gdyby ktoś zapętlił drzewo w panelu
        while ($parent && ! isset($ancestors[$parent->id])) {
            $ancestors[$parent->id] = $parent;
            $parent = $categories->get($parent->parent_id);
        }

        return array_reverse(array_values($ancestors));
    }

    private function title(object $category): string
    {
        $titles = json_decode($category->title ?? '', true);

        return ($titles['pl'] ?? null) ?: ($titles['en'] ?? null) ?: ($category->name ?: '(bez nazwy)');
    }

    /**
     * Oferta trzyma kopię kategorii w JSON: stanowisko w "position", a gdy wybrano sam zawód - w "profession".
     *
     * @return array{all: array<int, int[]>, active: array<int, int[]>}
     */
    private function offerIds(): array
    {
        $offers = ['all' => [], 'active' => []];
        $projects = DB::table('projects')
            ->select('id', 'category', 'categorySub', 'profession', 'position', 'is_active')
            ->lazyById(1000);

        foreach ($projects as $project) {
            $ids = array_unique(array_filter(array_map(
                fn (?string $json) => $this->categoryId($json),
                [$project->category, $project->categorySub, $project->profession, $project->position],
            )));

            foreach ($ids as $id) {
                $offers['all'][$id][] = $project->id;

                if ($project->is_active) {
                    $offers['active'][$id][] = $project->id;
                }
            }
        }

        return $offers;
    }

    /**
     * @return array<int, int>
     */
    private function countEvidence(): array
    {
        $counts = [];

        foreach (DB::table('candidate_evidence')->whereNotNull('position')->select('id', 'position')->lazyById(1000) as $evidence) {
            if ($id = $this->categoryId($evidence->position)) {
                $counts[$id] = ($counts[$id] ?? 0) + 1;
            }
        }

        return $counts;
    }

    private function categoryId(?string $json): ?int
    {
        $data = json_decode($json ?? '', true);

        // Część starszych rekordów ma JSON zapisany podwójnie (jako tekst)
        if (is_string($data)) {
            $data = json_decode($data, true);
        }

        $id = is_array($data) ? ($data['value'] ?? $data['id'] ?? null) : null;

        return is_numeric($id) ? (int) $id : null;
    }
}
