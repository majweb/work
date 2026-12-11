<?php

namespace App\Services\Newsletter;

use App\Models\Category;
use App\Models\NewsletterCampaign;
use App\Models\Project;
use Illuminate\Support\Str;

/**
 * Składa HTML newslettera z szablonu resources/newsletter/template.html.
 */
class NewsletterRenderer
{
    // Języki pisane od prawej do lewej (spośród języków portalu)
    public const RTL_LOCALES = ['ar', 'he', 'fa', 'ps', 'dv'];

    // Stałe teksty szablonu po polsku - tłumaczone razem z treścią wysyłki
    public const FIXED_TEXTS = [
        'offers_heading' => 'Polecane oferty',
        'offer_button' => 'Zobacz',
        'categories_heading' => 'Oferty pracy według branży',
        // Stopka prawna (informacja handlowa, RODO). Linki jako <a> z umownym href - renderer podstawia adresy
        // i escapuje resztę tekstu (footerHtml). Dane spółki zostają bez tłumaczenia.
        'footer_commercial' => 'Niniejsza wiadomość ma charakter informacji handlowej i została wysłana na podstawie Twojej uprzedniej zgody lub w związku z łączącą nas relacją handlową.',
        'footer_controller' => 'Administrator danych / Nadawca: Work 4 You Global OÜ, Narva mnt 13-27, 10151 Tallinn, wpisana do estońskiego rejestru spółek pod numerem: 17504644, e-mail: contact@work4you.global.',
        'footer_rights' => 'Przysługuje Ci prawo dostępu do swoich danych osobowych, ich sprostowania, usunięcia, ograniczenia przetwarzania, prawo wniesienia sprzeciwu wobec marketingu bezpośredniego oraz prawo wycofania zgody w dowolnym momencie (bez wpływu na zgodność z prawem przetwarzania dokonanego przed jej wycofaniem). Masz również prawo wniesienia skargi do właściwego organu nadzorczego ds. ochrony danych osobowych w państwie swojego zwykłego pobytu, miejsca pracy lub miejsca popełnienia domniemanego naruszenia.',
        'footer_unsubscribe' => 'Jeśli nie chcesz otrzymywać od nas dalszych informacji handlowych, możesz bezpłatnie zrezygnować w dowolnym momencie, klikając <a href="[[remove]]">Wypisz się tutaj</a>. Twoje żądanie zostanie zrealizowane niezwłocznie (nie później niż w ciągu 10 dni roboczych, zgodnie z obowiązującymi przepisami).',
        'footer_privacy' => 'Szczegółowe informacje na temat zasad przetwarzania i ochrony Twoich danych osobowych znajdziesz w naszej <a href="{{privacy_url}}">Polityce Prywatności</a>.',
        // Zapasowy tekst linku wypisu - doklejany do akapitu, gdyby tłumaczenie zgubiło w nim link (GetResponse wymaga [[remove]])
        'unsubscribe_text' => 'Wypisz się',
    ];

    public const FOOTER_KEYS = ['footer_commercial', 'footer_controller', 'footer_rights', 'footer_unsubscribe', 'footer_privacy'];

    /**
     * Teksty wysyłki do przetłumaczenia (polski oryginał).
     *
     * @return array<string, string>
     */
    public function sourceTexts(NewsletterCampaign $campaign): array
    {
        $texts = array_filter([
            'subject' => $campaign->subject,
            'preheader' => $campaign->preheader,
            'title' => $campaign->title,
            'intro' => $campaign->intro,
            'content' => $campaign->content,
            'cta_text' => $campaign->cta_text,
        ], fn ($value) => filled($value));

        $fixed = self::FIXED_TEXTS;
        // Nagłówek branż tłumaczymy tylko, gdy wysyłka ma branże
        if (empty($campaign->category_ids)) {
            unset($fixed['categories_heading']);
        }

        return $texts + $fixed;
    }

    /**
     * @param  array<string, string>  $texts  przetłumaczone teksty (klucze jak w sourceTexts)
     */
    public function render(NewsletterCampaign $campaign, string $locale, array $texts): string
    {
        $html = file_get_contents(resource_path('newsletter/template.html'));
        $rtl = in_array($locale, self::RTL_LOCALES, true);

        $html = $this->renderOffers($html, $campaign->offer_ids ?? [], $locale, $texts['offer_button'] ?? self::FIXED_TEXTS['offer_button']);
        $html = $this->renderCategories($html, $campaign->category_ids ?? [], $locale);
        $html = $this->renderCta($html, $texts['cta_text'] ?? null, $campaign->cta_url);

        $values = [
            'lang' => e($locale),
            'dir' => $rtl ? 'rtl' : 'ltr',
            'align' => $rtl ? 'right' : 'left',
            'subject' => e($texts['subject'] ?? ''),
            'preheader' => e($texts['preheader'] ?? ''),
            'title' => e($texts['title'] ?? ''),
            'intro' => e($texts['intro'] ?? ''),
            // Treść pochodzi z edytora w panelu admina - to HTML, nie jest escapowana
            'content' => $texts['content'] ?? '',
            'offers_heading' => e($texts['offers_heading'] ?? self::FIXED_TEXTS['offers_heading']),
            'categories_heading' => e($texts['categories_heading'] ?? self::FIXED_TEXTS['categories_heading']),
        ];
        foreach (self::FOOTER_KEYS as $key) {
            $values[$key] = $this->footerHtml($texts[$key] ?? self::FIXED_TEXTS[$key]);
        }
        if (! str_contains($values['footer_unsubscribe'], 'href="[[remove]]"')) {
            $values['footer_unsubscribe'] .= ' '.$this->footerHtml('<a href="[[remove]]">'.($texts['unsubscribe_text'] ?? self::FIXED_TEXTS['unsubscribe_text']).'</a>');
        }

        // Najpierw usuwamy komentarz z opisem znaczników, żeby nie trafił do maila
        $html = preg_replace('/<!--\s*Szablon newslettera.*?-->\s*/s', '', $html, 1);

        return str_replace(
            array_map(fn ($key) => '{{'.$key.'}}', array_keys($values)),
            array_values($values),
            $html
        );
    }

    /**
     * Dane karty oferty w danym języku: stanowisko, miejsce, wynagrodzenie, link.
     *
     * @return array{title: string, location: string, salary: string, url: string}
     */
    public function offerData(Project $project, string $locale): array
    {
        $position = $project->position ?: $project->profession;
        $title = $position['allTranslations']['title'][$locale]
            ?? $position['allTranslations']['title']['pl']
            ?? $position['name']
            ?? ($project->title[$locale] ?? $project->title['pl'] ?? '');

        $country = $project->countryWork['allTranslations'][$locale] ?? $project->countryWork['name'] ?? '';
        $location = implode(', ', array_filter([$project->cityWork, $country]));

        $amount = $this->formatAmount($project->basicSalaryFrom);
        if ($project->basicSalaryTo && (float) $project->basicSalaryTo > (float) $project->basicSalaryFrom) {
            $amount .= '–'.$this->formatAmount($project->basicSalaryTo);
        }
        $salaryType = $project->salary_type ? __('translate.'.$project->salary_type, [], $locale) : '';
        $salary = trim($amount.' '.($project->currency['name'] ?? '').' '.$salaryType);

        return [
            'title' => (string) $title,
            'location' => $location,
            'salary' => $salary,
            'url' => route('front.projects.single', $project),
        ];
    }

    protected function renderOffers(string $html, array $offerIds, string $locale, string $buttonText): string
    {
        $projects = $offerIds
            ? Project::active()->whereIn('id', $offerIds)->get()->sortBy(fn ($p) => array_search($p->id, $offerIds))
            : collect();

        if ($projects->isEmpty()) {
            return preg_replace('/<!-- OFFERS:START.*?<!-- OFFERS:END -->\s*/s', '', $html);
        }

        preg_match('/<!-- OFFER:START.*?-->(.*?)<!-- OFFER:END -->/s', $html, $match);
        $block = $match[1];

        $items = $projects->map(function (Project $project) use ($block, $locale, $buttonText) {
            $offer = $this->offerData($project, $locale);

            return str_replace(
                ['{{offer_title}}', '{{offer_location}}', '{{offer_salary}}', '{{offer_url}}', '{{offer_button}}'],
                [e($offer['title']), e($offer['location']), e($offer['salary']), e($offer['url']), e($buttonText)],
                $block
            );
        })->implode('');

        return preg_replace('/<!-- OFFER:START.*?<!-- OFFER:END -->/s', str_replace(['\\', '$'], ['\\\\', '\\$'], $items), $html);
    }

    /**
     * Branże (kategorie główne) jako przyciski z nazwą w języku odbiorcy, prowadzące do ofert z danej branży.
     */
    protected function renderCategories(string $html, array $categoryIds, string $locale): string
    {
        $categories = $categoryIds
            ? Category::whereIn('id', $categoryIds)->get()->sortBy(fn ($c) => array_search($c->id, $categoryIds))
            : collect();

        if ($categories->isEmpty()) {
            return preg_replace('/<!-- CATEGORIES:START.*?<!-- CATEGORIES:END -->\s*/s', '', $html);
        }

        preg_match('/<!-- CATEGORY:START.*?-->(.*?)<!-- CATEGORY:END -->/s', $html, $match);
        $block = $match[1];

        $items = $categories->map(fn (Category $category) => str_replace(
            ['{{category_name}}', '{{category_url}}'],
            [
                e(Str::ucfirst($category->getTranslation('title', $locale, false) ?: $category->getTranslation('title', 'en', false) ?: $category->getTranslation('title', 'pl'))),
                e(route('front.projects', ['category' => $category->id])),
            ],
            $block
        ))->implode('');

        return preg_replace('/<!-- CATEGORY:START.*?<!-- CATEGORY:END -->/s', str_replace(['\\', '$'], ['\\\\', '\\$'], $items), $html);
    }

    protected function renderCta(string $html, ?string $text, ?string $url): string
    {
        // Bez tekstu lub adresu przycisk znika z maila
        if (blank($text) || blank($url)) {
            return preg_replace('/\s*<!-- Główny przycisk -->.*?<\/tr>\s*(?=\s*<!-- OFFERS:START|\s*<!-- CATEGORIES:START|\s*<!-- Stopka)/s', "\n", $html);
        }

        return str_replace(['{{cta_text}}', '{{cta_url}}'], [e($text), e($url)], $html);
    }

    /**
     * Akapit stopki: tekst escapowany, a z linków zostają tylko dwa znane - wypis ([[remove]], znacznik GetResponse)
     * i polityka prywatności ({{privacy_url}}). Inne tagi i adresy z tłumaczenia są usuwane.
     */
    protected function footerHtml(string $text): string
    {
        $targets = ['[[remove]]' => '[[remove]]', '{{privacy_url}}' => route('front.privacy')];
        $html = '';
        $position = 0;

        preg_match_all('/<a\b[^>]*\bhref\s*=\s*"([^"]*)"[^>]*>(.*?)<\/a>/is', $text, $links, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
        foreach ($links as [$whole, $href, $label]) {
            $html .= e(strip_tags(substr($text, $position, $whole[1] - $position)));
            $label = e(strip_tags($label[0]));
            $html .= isset($targets[$href[0]])
                ? '<a href="'.e($targets[$href[0]]).'" target="_blank" style="color:#ffffff; text-decoration:underline;">'.$label.'</a>'
                : $label;
            $position = $whole[1] + strlen($whole[0]);
        }

        return $html.e(strip_tags(substr($text, $position)));
    }

    protected function formatAmount($value): string
    {
        $number = (float) $value;

        return number_format($number, fmod($number, 1.0) ? 2 : 0, ',', ' ');
    }
}
