<?php

declare(strict_types=1);

/**
 * Builds the static public site of Turnario into dist/.
 *
 *   php build/build.php [--env=prod|qa]
 *
 * The page templates are the ones the API used to render (Twig + the `web` and `enums` translation catalogs); here
 * they are rendered once per language: Italian at the root (/funzioni), English under /en (/en/funzioni). The
 * values that change per environment (public host, web app, stores, mailboxes) come from config/<env>.json.
 */

require __DIR__ . '/../vendor/autoload.php';

use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Translation\Loader\YamlFileLoader;
use Symfony\Component\Translation\Translator;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;
use Twig\TwigFilter;
use Twig\TwigFunction;

const LOCALES = ['it', 'en'];
const DEFAULT_LOCALE = 'it';

$root = \dirname(__DIR__);
$env = 'prod';
foreach (\array_slice($argv, 1) as $arg) {
    if (\str_starts_with($arg, '--env=')) {
        $env = \substr($arg, 6);
    }
}
$configFile = "$root/config/$env.json";
if (!\is_file($configFile)) {
    \fwrite(\STDERR, "Unknown environment '$env' (no $configFile)\n");
    exit(1);
}
/** @var array<string, mixed> $config */
$config = \json_decode((string) \file_get_contents($configFile), true, flags: \JSON_THROW_ON_ERROR);
/** @var array<string, mixed> $catalog prices and corps, see data/catalog.json */
$catalog = \json_decode((string) \file_get_contents("$root/data/catalog.json"), true, flags: \JSON_THROW_ON_ERROR);

$siteUrl = \rtrim((string) $config['siteUrl'], '/');
$dynamicUrl = \rtrim((string) $config['dynamicUrl'], '/');
$webAppUrl = \rtrim((string) $config['webAppUrl'], '/');
$dist = "$root/dist";

// Static pages: route => [path, indexed in the sitemap, translated to English]. Legal texts are Italian only.
$pages = [
    'web_home' => ['/', true],
    'web_features' => ['/funzioni', true],
    'web_pricing' => ['/prezzi', true],
    'web_support' => ['/supporto', true],
    'web_terms' => ['/terms', true],
    'web_privacy' => ['/privacy', true],
    'web_cookie' => ['/cookie', true],
];
// Pages that need the backend (forms with a token, account deletion): always served by the API.
$dynamicRoutes = [
    'web_waitlist' => '/in-arrivo',
    'web_delete_account' => '/delete-account',
];
$corpsSlugs = \array_column($catalog['corps'], 'value');

$translator = new Translator(DEFAULT_LOCALE);
$translator->setFallbackLocales([DEFAULT_LOCALE]);
$translator->addLoader('yaml', new YamlFileLoader());
foreach (LOCALES as $locale) {
    foreach (['web', 'enums'] as $domain) {
        $translator->addResource('yaml', "$root/translations/$domain.$locale.yaml", $locale, $domain);
    }
    // While the Google Play app is not published (androidStoreUrl empty) the texts say "presto su Android".
    if (($config['androidStoreUrl'] ?? '') === '') {
        $translator->addResource('yaml', "$root/translations/web.android-soon.$locale.yaml", $locale, 'web');
    }
}

/** What the templates ask of `app.request`: the current route and its parameters. */
final class RequestStub
{
    public object $attributes;

    public function __construct(public string $route, public array $params)
    {
        $this->attributes = new class($route, $params) {
            public function __construct(private string $route, private array $params) {}

            public function get(string $key): mixed
            {
                return match ($key) {
                    '_route' => $this->route,
                    '_route_params' => $this->params,
                    default => null,
                };
            }
        };
    }
}

$currentLocale = DEFAULT_LOCALE;

$twig = new Environment(new FilesystemLoader("$root/templates"), ['strict_variables' => true, 'autoescape' => 'html']);
$twig->addFilter(new TwigFilter('trans', static fn (string $id, array $params = [], ?string $domain = null, ?string $locale = null): string => $translator->trans($id, $params, $domain, $locale)));
$twig->addFunction(new TwigFunction('price', static function (float|int $cents, string $locale, string $currency = 'EUR'): string {
    $formatted = (new NumberFormatter($locale, NumberFormatter::CURRENCY))->formatCurrency($cents / 100, $currency);

    return $formatted === false ? \sprintf('%.2f %s', $cents / 100, $currency) : $formatted;
}));
// Corps not open yet ("In arrivo") and recently released ("Nuovo"): CORPS_SOON / CORPS_NEW (comma separated codes) are set by the
// workflow from GET /api/corps/status; config/*.json ("corpsSoon", "corpsNew") is the fallback when the API is unreachable.
$corpsList = static fn (string $env, string $key): array => \array_values(\array_filter(\array_map(
    static fn (string $c): string => \mb_strtoupper(\trim($c)),
    \explode(',', ($v = \getenv($env)) !== false && $v !== '' ? $v : (string) ($config[$key] ?? '')),
)));
$corpsSoon = $corpsList('CORPS_SOON', 'corpsSoon');
$corpsNew = $corpsList('CORPS_NEW', 'corpsNew');
$twig->addFunction(new TwigFunction('corps_badge', static fn (string $code): ?string => \in_array(\mb_strtoupper($code), $corpsSoon, true) ? 'soon' : (\in_array(\mb_strtoupper($code), $corpsNew, true) ? 'new' : null)));
$twig->addGlobal('corpsStatus', 'soon=' . \implode(',', $corpsSoon) . ';new=' . \implode(',', $corpsNew));
$twig->addFunction(new TwigFunction('month_title', static fn (DateTimeInterface $d, string $locale): string => \mb_convert_case((string) (new IntlDateFormatter($locale, IntlDateFormatter::NONE, IntlDateFormatter::NONE, $d->getTimezone(), null, 'LLLL yyyy'))->format($d), \MB_CASE_TITLE)));
$twig->addFunction(new TwigFunction('enum_cases', static fn (string $enum): array => $enum === 'App\\Enum\\CorpsLandingEnum' ? $catalog['corps'] : throw new RuntimeException("Unknown enum $enum")));
$twig->addFunction(new TwigFunction('constant', static fn (string $name): mixed => $catalog['constants'][$name] ?? (\defined($name) ? \constant($name) : throw new RuntimeException("Unknown constant $name"))));
$twig->addFunction(new TwigFunction('store_badge', static function (string $store, string $locale) use ($root): ?string {
    foreach ([$locale, 'en'] as $candidate) {
        foreach (['svg', 'png'] as $ext) {
            $name = \sprintf('%s-%s.%s', $store, $candidate, $ext);
            if (\is_file("$root/public/images/badges/$name")) {
                return '/images/badges/' . $name;
            }
        }
    }

    return null;
}));
$twig->addFunction(new TwigFunction('path', static function (string $route, array $params = []) use (&$currentLocale, $pages, $dynamicRoutes, $dynamicUrl): string {
    if (isset($dynamicRoutes[$route])) {
        return $dynamicUrl . $dynamicRoutes[$route] . ($params === [] ? '' : '?' . \http_build_query($params));
    }
    $prefix = $currentLocale === DEFAULT_LOCALE ? '' : '/' . $currentLocale;
    if ($route === 'web_corps') {
        return $prefix . '/turni-' . $params['slug'];
    }
    $path = $pages[$route][0] ?? throw new RuntimeException("Unknown route $route");
    // Legal texts exist in Italian only.
    if (\in_array($route, ['web_terms', 'web_privacy', 'web_cookie'], true)) {
        return $path;
    }

    return $path === '/' ? ($prefix === '' ? '/' : $prefix . '/') : $prefix . $path;
}));

$site = [
    'baseUrl' => $siteUrl,
    'webAppUrl' => $webAppUrl,
    'signInUrl' => $webAppUrl === '' ? '' : $webAppUrl . '/accedi',
    'signUpUrl' => $webAppUrl === '' ? '' : $webAppUrl . '/registrati',
    'iosStoreUrl' => (string) $config['iosStoreUrl'],
    'androidStoreUrl' => (string) $config['androidStoreUrl'],
    'supportEmail' => (string) $config['supportEmail'],
];
$twig->addGlobal('site', $site);
$twig->addGlobal('consent', ['categories' => []]);

// LIFETIME_ON_SALE=1|0 (set by the scheduled workflow from GET /api/plans) wins over the config file.
$lifetimeEnv = \getenv('LIFETIME_ON_SALE');
$lifetimeOnSale = $lifetimeEnv === false || $lifetimeEnv === '' ? ($config['lifetimeOnSale'] ?? false) === true : $lifetimeEnv === '1';
// The lifetime plan is shown only while "lifetimeOnSale" is true in config/*.json (the sale windows themselves are managed by the API).
$plans = \array_values(\array_filter(
    $catalog['plans'],
    static fn (array $p): bool => $p['code'] !== 'lifetime' || $lifetimeOnSale,
));
$context = [
    'features' => \array_map(static fn (string $n): array => ['name' => $n], $catalog['features']),
    'plans' => $plans,
    'offers' => $catalog['offers'],
    'monthlyAmount' => $catalog['monthlyAmount'],
    'lifetimeAmount' => $catalog['lifetimeAmount'],
    'lifetimeDays' => $catalog['lifetimeDays'],
    'version' => $config['legalVersion'],
    'contactEmail' => $config['legalContactEmail'],
];

$write = static function (string $path, string $content) use ($dist): void {
    // GitHub Pages answers /funzioni with funzioni.html, no redirect: the address stays the canonical one.
    $file = $dist . (\str_ends_with($path, '/') ? $path . 'index.html' : $path . '.html');
    \is_dir(\dirname($file)) || \mkdir(\dirname($file), 0o777, true);
    \file_put_contents($file, $content);
};

// Fresh dist/.
\is_dir($dist) && \array_map('unlink', \array_filter(\glob("$dist/*") ?: [], 'is_file'));
(new Filesystem())->remove($dist);

/** @var list<array{path: string, locale: string, route: string}> $built */
$built = [];
foreach (LOCALES as $locale) {
    $currentLocale = $locale;
    $prefix = $locale === DEFAULT_LOCALE ? '' : '/' . $locale;
    $jobs = [];
    foreach ($pages as $route => [$path]) {
        $legal = \in_array($route, ['web_terms', 'web_privacy', 'web_cookie'], true);
        if ($legal && $locale !== DEFAULT_LOCALE) {
            continue;
        }
        $template = match ($route) {
            'web_home' => 'web/site/home.html.twig',
            'web_features' => 'web/site/features.html.twig',
            'web_pricing' => 'web/site/pricing.html.twig',
            'web_support' => 'web/site/support.html.twig',
            'web_terms' => 'legal/terms.html.twig',
            'web_privacy' => 'legal/privacy.html.twig',
            'web_cookie' => 'legal/cookie.html.twig',
        };
        $jobs[] = [$route, $legal ? $path : ($path === '/' ? $prefix . '/' : $prefix . $path), $template, []];
    }
    foreach ($catalog['corps'] as $landing) {
        $jobs[] = ['web_corps', $prefix . '/turni-' . $landing['value'], 'web/site/corps.html.twig', ['landing' => $landing]];
    }

    foreach ($jobs as [$route, $path, $template, $extra]) {
        $params = isset($extra['landing']) ? ['slug' => $extra['landing']['value']] : [];
        $alternates = [];
        if (!\in_array($route, ['web_terms', 'web_privacy', 'web_cookie'], true)) {
            $base = \preg_replace('#^/en(?=/|$)#', '', $path) ?: '/';
            foreach (LOCALES as $alt) {
                $altPath = $alt === DEFAULT_LOCALE ? $base : ($base === '/' ? '/en/' : '/en' . $base);
                $alternates[] = ['locale' => $alt, 'url' => $siteUrl . $altPath];
            }
        }
        $html = $twig->render($template, [
            ...$context,
            'alternates' => $alternates,
            ...$extra,
            'locale' => $locale,
            'app' => ['request' => new RequestStub($route, $params)],
        ]);
        $write($path, $html);
        $built[] = ['path' => $path, 'locale' => $locale, 'route' => $route];
    }
}

// Sitemap: every indexed page in both languages, with the alternates.
$indexed = [];
foreach ($built as $page) {
    if ($page['route'] === 'web_corps' || ($pages[$page['route']][1] ?? false)) {
        $indexed[] = $page;
    }
}
$unprefixed = static fn (string $path): string => \preg_replace('#^/en(?=/|$)#', '', $path) ?: '/';
$entries = '';
foreach ($indexed as $page) {
    $base = $unprefixed($page['path']);
    $alternates = '';
    // Legal texts exist in Italian only: no alternates.
    foreach (\in_array($page['route'], ['web_terms', 'web_privacy', 'web_cookie'], true) ? [] : LOCALES as $alt) {
        $altPath = $alt === DEFAULT_LOCALE ? $base : ($base === '/' ? '/en/' : '/en' . $base);
        $alternates .= \sprintf('<xhtml:link rel="alternate" hreflang="%s" href="%s"/>', $alt, $siteUrl . $altPath);
    }
    $entries .= \sprintf("  <url><loc>%s</loc>%s</url>\n", $siteUrl . $page['path'], $alternates);
}
\file_put_contents("$dist/sitemap.xml", "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<urlset xmlns=\"http://www.sitemaps.org/schemas/sitemap/0.9\" xmlns:xhtml=\"http://www.w3.org/1999/xhtml\">\n$entries</urlset>\n");

// robots.txt: open to search engines and to the AI crawlers (training, search and on-demand fetchers); QA stays closed.
$aiBots = ['GPTBot', 'OAI-SearchBot', 'ChatGPT-User', 'ClaudeBot', 'Claude-User', 'Claude-SearchBot', 'anthropic-ai', 'PerplexityBot', 'Perplexity-User', 'Google-Extended', 'Applebot', 'Applebot-Extended', 'Bingbot', 'CCBot', 'Meta-ExternalAgent', 'Amazonbot', 'DuckAssistBot', 'MistralAI-User', 'cohere-ai'];
if ($config['indexable']) {
    $robots = "User-agent: *\nAllow: /\n\n";
    foreach ($aiBots as $bot) {
        $robots .= "User-agent: $bot\nAllow: /\n\n";
    }
    $robots .= "Sitemap: $siteUrl/sitemap.xml\n";
} else {
    $robots = "User-agent: *\nDisallow: /\n";
}
\file_put_contents("$dist/robots.txt", $robots);

// llms.txt: a short, plain-text map of the site for language models (https://llmstxt.org).
if ($config['indexable']) {
    $t = static fn (string $id, array $p = [], string $loc = DEFAULT_LOCALE): string => $translator->trans($id, $p, 'web', $loc);
    $llms = "# Turnario\n\n> " . $t('site.home.description') . "\n\n";
    $llms .= "Turnario è un'app per iPhone" . ($config['androidStoreUrl'] === '' ? ' e web (Android in arrivo)' : ', Android e web') . " che calcola i turni delle turnazioni (Polizia di Stato, Vigili del Fuoco, Carabinieri, Sanità) e tiene il conto di ferie, permessi, straordinari e banche ore. Il calendario è gratuito; Premium è a pagamento con prova gratuita.\n\n## Pagine principali\n\n";
    $llms .= "- [Home]($siteUrl/): " . $t('site.home.title') . "\n";
    $llms .= "- [Funzioni]($siteUrl/funzioni): " . $t('site.features_page.description') . "\n";
    $llms .= "- [Prezzi]($siteUrl/prezzi): " . $t('site.pricing.description', ['%price%' => (string) \number_format($catalog['monthlyAmount'] / 100, 2, ',', '')]) . "\n";
    $llms .= "- [Supporto e domande frequenti]($siteUrl/supporto): " . $t('site.support.description') . "\n\n## Per corpo\n\n";
    foreach ($catalog['corps'] as $landing) {
        $llms .= "- [" . $t($landing['translationPrefix'] . '.title') . "]($siteUrl/turni-{$landing['value']}): " . $t($landing['translationPrefix'] . '.description') . "\n";
    }
    $llms .= "\n## Altro\n\n- [Web app]($webAppUrl): accesso all'app web\n- [Privacy]($siteUrl/privacy)\n- [Termini]($siteUrl/terms)\n- [English version]($siteUrl/en/)\n- Contatti: {$config['supportEmail']}\n";
    \file_put_contents("$dist/llms.txt", $llms);
}

// Static assets, the custom domain for GitHub Pages and the 404 page.
(new Filesystem())->mirror("$root/public", $dist);
\file_put_contents("$dist/CNAME", \parse_url($siteUrl, \PHP_URL_HOST) . "\n");
\file_put_contents("$dist/.nojekyll", '');
\file_put_contents("$dist/404.html", $twig->render('web/site/not_found.html.twig', ['locale' => DEFAULT_LOCALE, 'app' => ['request' => new RequestStub('web_home', [])], ...$context]));

echo \sprintf("Built %d pages for %s into %s\n", \count($built), $siteUrl, $dist);
