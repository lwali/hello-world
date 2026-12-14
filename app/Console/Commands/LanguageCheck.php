<?php

namespace App\Console\Commands;

use App\Support\Language;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;

/**
 * Finds every English sentence the screens show and says which of them have no
 * Swahili yet in lang/sw.json. Run it after building or changing a screen:
 *
 *   php artisan language:check            lists what is missing and what is no longer used
 *   php artisan language:check --add      also adds the missing ones to lang/sw.json with an
 *                                         empty translation, ready to be filled in
 *
 * A sentence with an empty translation is shown in English until it is filled in.
 * The tests run this check, so a screen cannot be merged with wording that has no Swahili.
 */
class LanguageCheck extends Command
{
    protected $signature = 'language:check {--add : add the missing sentences to the language files, empty} {--unused : also list wording that no screen asks for}';

    protected $description = 'List screen wording that has no Swahili yet';

    public function handle(): int
    {
        $failed = false;

        foreach (array_keys(Language::NAMES) as $locale) {
            if ($locale === 'en') {
                continue;       // the screens are written in English
            }

            $path = lang_path($locale.'.json');
            $have = File::exists($path) ? json_decode(File::get($path), true, flags: JSON_THROW_ON_ERROR) : [];
            $used = self::used();

            $missing = array_values(array_filter($used, fn ($text) => trim((string) ($have[$text] ?? '')) === ''));
            $unused = array_values(array_diff(array_keys($have), $used));

            $this->line(Language::NAMES[$locale].': '.count($used).' sentences on the screens, '.count($missing).' without wording, '.count($unused).' not asked for by a screen (names that come from the database are among them).');

            foreach ($missing as $text) {
                $this->line('  missing: '.$text);
            }
            // wording that comes from the database (role names, what a permission allows,
            // the standard giving names) is in the file too, so 'not used' is only a hint
            foreach ($this->option('unused') ? $unused : [] as $text) {
                $this->line('  not used: '.$text);
            }

            if ($missing && $this->option('add')) {
                foreach ($missing as $text) {
                    $have[$text] ??= '';
                }
                File::put($path, json_encode($have, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n");
                $this->line('  Added to '.$path.' with empty wording.');
            }

            $failed = $failed || $missing !== [];
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    /** @return list<string> every English sentence the code hands to the language files */
    public static function used(): array
    {
        $found = [];
        $add = function (string $text) use (&$found) {
            if (trim($text) !== '' && preg_match('/\p{L}{2}/u', $text)) {
                $found[$text] = true;
            }
        };
        $single = "'((?:[^'\\\\]|\\\\.)*)'";
        $double = '"((?:[^"\\\\]|\\\\.)*)"';
        $plain = fn (string $quoted) => str_replace(["\\'", '\\\\'], ["'", '\\'], $quoted);

        $files = array_merge(
            File::allFiles(app_path()), File::allFiles(resource_path('views')), [new \SplFileInfo(config_path('menu.php'))],
        );

        foreach ($files as $file) {
            $code = File::get($file->getPathname());

            // 1. __('...'), trans_choice('...') and the receipt slip's $slip('...')
            preg_match_all('/(?:\b__|\btrans_choice|\$slip)\(\s*'.$single.'/', $code, $m);
            array_map(fn ($text) => $add($plain($text)), $m[1]);
            preg_match_all('/(?:\b__|\btrans_choice)\(\s*'.$double.'/', $code, $m);
            array_map(fn ($text) => $add(stripcslashes($text)), $m[1]);

            // 2. <x-input label="..." hint="..." empty="..." placeholder="...">: the component translates them
            if (str_ends_with($file->getFilename(), '.blade.php')) {
                preg_match_all('/\b(?:label|hint|empty|placeholder)="([^"{}]+)"/', $code, $m);
                array_map(fn ($text) => $add(html_entity_decode($text)), $m[1]);
            }

            // 3. the screen's title: #[Title('...')]
            preg_match_all('/#\[Title\('.$single.'\)\]/', $code, $m);
            array_map(fn ($text) => $add($plain($text)), $m[1]);

            // 4. constants whose words are shown through __() or Labels::of(): one marked "@translated"
            //    in its comment, or every constant of a class marked "@translated-all"
            $all = str_contains($code, '@translated-all');
            preg_match_all('/(@translated(?:(?!\*\/).)*\*\/\s*)?(?:public|private|protected)\s+const\s+\w+\s*=\s*(.*?);\n/s', $code, $lists, PREG_SET_ORDER);
            foreach ($lists as [, $marked, $list]) {
                if (! $all && $marked === '') {
                    continue;
                }
                preg_match_all('/(?:=>\s*|\[\s*|,\s*)'.$single.'(?!\s*=>)/', $list, $m);
                array_map(fn ($text) => $add($plain($text)), $m[1]);
                if (preg_match('/^'.$single.'$/', trim($list), $one)) {
                    $add($plain($one[1]));
                }
            }

            // 5. the menu: 'label' => '...' and its heading, 'group' => '...'
            if ($file->getFilename() === 'menu.php') {
                preg_match_all("/'(?:label|group)'\\s*=>\\s*".$single.'/', $code, $m);
                array_map(fn ($text) => $add($plain($text)), $m[1]);
            }

            // 6. field names given to validate(): attributes: ['voidReason' => 'reason']
            preg_match_all('/(?:attributes:\s*\[|^\s*\],\s*\[|\],\s*\n?\s*\[)([^\[\]]*)\]\s*\);/m', $code, $names);
            foreach ($names[1] as $list) {
                preg_match_all('/=>\s*'.$single.'/', $list, $m);
                foreach ($m[1] as $text) {
                    if (! preg_match('/[|:]|^(required|nullable|string|array|uuid|integer|numeric|boolean|file)$/', $text)) {
                        $add($plain($text));
                    }
                }
            }
        }

        $found = array_keys($found);
        sort($found, SORT_FLAG_CASE | SORT_STRING);

        return $found;
    }
}
