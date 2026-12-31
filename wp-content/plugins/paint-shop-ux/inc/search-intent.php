<?php
/** Small local dictionary. Only code() and labels() are safe for reporting. */
defined('ABSPATH') || exit;

final class PSU_Search_Intent {
    // Priority is intentional. "Paints for glass" is a glass search, not general paint.
    // Forms match complete words, never substrings of names, addresses or product codes.
    private const GROUPS = [
        'textile'=>['тканин','тканина ткань ткани тканям тканин тканини тканині тканину тканинах текстиль текстилю текстиля текстильна текстильні текстильные текстильная текстилка батик setacolor сетаколор textile textiles fabric fabrics'],
        'glass'=>['склу','скло склу скла склі стекло стеклу стекла стекле стеклянный вітраж витраж вітражна витражная вітражні витражные vitrea vitrail вітреа витреа glass'],
        'ceramic'=>['кераміці','кераміка кераміки кераміці керамика керамике керамики ceramic ceramics'],
        'clay'=>['моделін','глина глины глини глину полімерка полимерка пластика cernit церніт цернит fimo фимо фімо моделін моделин clay'],
        'oil'=>['олійна','олійні олійна олійних масляная масляные масляних масляні масляных oil'],
        'acrylic'=>['акрилова','акрил акрилові акрилова акриловая акриловые акриловых акриловий акриловый acrylic'],
        'watercolor'=>['акварель','акварель акварелі акварели акварельні акварельные акварельная акварельна aquarelle watercolor'],
        'gouache'=>['гуаш','гуаш гуашь гуаші гуаши гуашеві гуашевые gouache'],
        'brushes'=>['пензель','пензлі пензлик пензлики пензель кисточки кисточка кисть кисти кистей brush brushes'],
        'canvas'=>['полотно','полотно полотна холст холсты холста canvas'],
        'markers'=>['маркер','маркер маркери маркеры фломастер фломастери фломастеры marker markers'],
        'contours'=>['контур','контур контури контуры контура outliner outliners contour contours'],
        'varnish'=>['лак','лак лаки лака лаку varnish'],
        'glue'=>['клей','клей клеи клеї клея клею glue'],
        'paper'=>['папір','папір паперу бумага бумаги бумагу paper'],
        'pastel'=>['пастель','пастель пастелі пастели pastel'],
        'decoupage'=>['декупажу','декупаж декупажа декупажу decoupage'],
        'paint'=>['фарба','фарба фарби фарб фарбу фарбами краски краска красок краску красками paint paints'],
    ];
    private const BRANDS = [
        'pebeo'=>'pebeo pébéo pébeo pebéo пебео пэбэо пэбео пебэо',
        'kreul'=>'kreul креул кройль кройл кройель креуль',
        'cernit'=>'cernit церніт цернит серніт сернит', 'fimo'=>'фимо фімо fimo',
        'setacolor'=>'сетаколор setacolor', 'vitrea'=>'витреа вітреа vitrea',
    ];
    private const EXTRA = [
        'полимерная'=>'полімерний', 'полімерна'=>'полімерний', 'полимерный'=>'полімерний',
        'полімерний'=>'полімерний', 'полимерной'=>'полімерний', 'полімерної'=>'полімерний',
        'полимер'=>'полімерний', 'polymer'=>'полімерний',
        'кистью'=>'пензлем', 'белый'=>'білий', 'белая'=>'біла', 'черный'=>'чорний', 'чёрный'=>'чорний',
        'черная'=>'чорна', 'чёрная'=>'чорна', 'красный'=>'червоний', 'красная'=>'червона',
        'зеленый'=>'зелений', 'зелёный'=>'зелений', 'синий'=>'синій', 'желтый'=>'жовтий',
        'желтая'=>'жовта', 'золото'=>'золото', 'серебро'=>'срібло', 'прозрачный'=>'прозорий',
        'набор'=>'набір', 'наборы'=>'набір', 'набір'=>'набір', 'набори'=>'набір',
        'глянцевый'=>'глянцевий', 'матовый'=>'матовий', 'водный'=>'водний', 'для'=>'для', 'по'=>'по',
    ];
    // Product names in this index use different grammatical cases for the same surface.
    private const SURFACES = [
        'paint'=>['скла'=>'склу','тканини'=>'тканин','кераміки'=>'кераміці'],
        'markers'=>['склу'=>'скла','тканин'=>'тканини','кераміці'=>'кераміки'],
        'contours'=>['тканин'=>'тканини'],
    ];

    public static function labels(): array {
        return [
            'textile'=>__('Textile paints', 'paint-shop-ux'),
            'glass'=>__('Glass paints', 'paint-shop-ux'),
            'ceramic'=>__('Ceramic paints', 'paint-shop-ux'),
            'clay'=>__('Polymer clay', 'paint-shop-ux'),
            'oil'=>__('Oil paints', 'paint-shop-ux'),
            'acrylic'=>__('Acrylic paints', 'paint-shop-ux'),
            'watercolor'=>__('Watercolors', 'paint-shop-ux'),
            'gouache'=>__('Gouache', 'paint-shop-ux'),
            'brushes'=>__('Brushes', 'paint-shop-ux'),
            'canvas'=>__('Canvases', 'paint-shop-ux'),
            'markers'=>__('Markers', 'paint-shop-ux'),
            'contours'=>__('Outliners', 'paint-shop-ux'),
            'varnish'=>__('Varnishes', 'paint-shop-ux'),
            'glue'=>__('Glue', 'paint-shop-ux'),
            'paper'=>__('Paper', 'paint-shop-ux'),
            'pastel'=>__('Pastels', 'paint-shop-ux'),
            'decoupage'=>__('Decoupage', 'paint-shop-ux'),
            'paint'=>__('Paints', 'paint-shop-ux'),
            'sku'=>__('SKU or barcode', 'paint-shop-ux'),
            'other'=>__('Other searches', 'paint-shop-ux'),
        ];
    }

    private static function words(): array {
        static $map;
        if ($map === null) {
            $map = [];
            foreach (self::GROUPS as $code=>[$needle,$forms]) {
                foreach (explode(' ', $forms) as $word) $map[$word] = [$needle,$code];
            }
            foreach (self::SURFACES['paint'] as $form=>$term) $map[$form] = [$form,$map[$term][1]];
            foreach (explode(' ','фарфор фарфора фарфору порцеляна порцеляни порцеляні porcelaine porcelain') as $word) {
                $map[$word] = ['порцеляни','ceramic'];
            }
            foreach (self::BRANDS as $brand=>$forms) {
                foreach (explode(' ', $forms) as $word) $map[$word] = [$brand,$map[$word][1] ?? 'other'];
            }
            foreach (self::EXTRA as $word=>$replacement) $map[$word] = [$replacement,'other'];
        }
        return $map;
    }

    private static function keyboards(): array {
        static $maps;
        if ($maps === null) {
            $keys = str_split("qwertyuiop[]asdfghjkl;'zxcvbnm,.");
            foreach (['йцукенгшщзхїфівапролджєячсмитьбю','йцукенгшщзхъфывапролджэячсмитьбю'] as $row) {
                $map = array_combine($keys, mb_str_split($row));
                $maps[] = $map;
                $maps[] = array_flip($map);
            }
        }
        return $maps;
    }

    /** Unknown words are preserved. Layout correction needs a dictionary hit. */
    private static function parse(string $text): array {
        $words = self::words();
        $codes = [];
        $brand = '';
        $normalized = preg_replace_callback("~[\\p{L}\\p{N}\\[\\];',.]+~u", static function ($match) use ($words, &$codes, &$brand) {
            $token = mb_strtolower($match[0]);
            $entry = $words[$token] ?? null;
            if (!$entry) {
                foreach (self::keyboards() as $layout) {
                    $entry = $words[strtr($token, $layout)] ?? null;
                    if ($entry) break;
                }
            }
            if (!$entry) return $match[0];
            [$value,$code] = $entry;
            $codes[$code] = true;
            if (isset(self::BRANDS[$value])) $brand = $value;
            return $value;
        }, $text) ?? $text;
        $code = array_key_first(array_intersect_key(self::GROUPS, $codes)) ?? 'other';
        if ($code !== 'other') {
            $normalized = preg_replace('/\s+(?:для|по|for|on)\s+/iu', ' ', $normalized);
            foreach (self::SURFACES as $product=>$forms) {
                if (!isset($codes[$product])) continue;
                $normalized = preg_replace_callback('/\p{L}+/u',static fn($m)=>$forms[$m[0]] ?? $m[0],$normalized);
                break;
            }
        }
        return [$code,trim($normalized),$brand];
    }

    public static function code($raw): string {
        if (!is_string($raw) || strlen($raw)>400 || mb_strlen($raw)>100) return 'other';
        $raw = trim($raw);
        $code = self::parse($raw)[0];
        if ($code !== 'other') return $code;
        return preg_match('/^\d{6,18}$/D', $raw) || self::sku_candidates($raw) ? 'sku' : 'other';
    }

    public static function normalize(string $text): string {
        return mb_strlen($text) > 100 ? $text : self::parse($text)[1];
    }

    /** Single broader indexed query, never interpolated into a URL or report. */
    public static function related(string $text): string {
        if (mb_strlen($text) > 100) return '';
        [$code,$normalized,$brand] = self::parse($text);
        $term = self::GROUPS[$code][0] ?? $brand;
        if ($code==='ceramic' && str_contains($normalized,'порцеляни')) $term='порцеляни';
        foreach (self::SURFACES['paint'] as $form=>$generic) {
            if ($term===$generic && str_contains($normalized,$form)) $term=$form;
        }
        if ($term === '' && ($variants = self::sku_candidates($text))) {
            preg_match('/^[A-Z]+/', $variants[0], $prefix);
            $term = ['KR'=>'kreul', 'P'=>'pebeo', 'CL'=>'clairefontaine'][$prefix[0]] ?? '';
        }
        return mb_strtolower($normalized) === $term ? '' : $term;
    }

    /** Only finite separator variants. No SQL string transformations or LIKE. */
    public static function sku_candidates(string $text): array {
        if (strlen($text)>64 || !preg_match('/[0-9]/', $text)) return [];
        $compact = preg_replace('/[\s\p{Pd}−]+/u', '', mb_strtolower($text));
        if (!$compact || preg_match('/^(\p{L}+)[0-9]/u',$compact,$prefix) && isset(self::words()[$prefix[1]])) return [];
        // Keep the original alphabet. Supplier prefixes and the body may use
        // different scripts (РСУ-GPA1832535), or the same one (DR-DU816R).
        $found = [];
        if (preg_match('~^([\p{Latin}\p{Cyrillic}]{1,12})([0-9]{1,12})([0-9\p{Latin}\p{Cyrillic}/.,#_]{0,12})$~uD', $compact, $pieces)) {
            [, $letters, $digits, $end] = $pieces;
            $len = mb_strlen($letters);
            if ($len <= 2 && strlen($digits) < 3 && $end === '') return []; // A4, B2, etc.
            // Literal formats in the catalogue. Preserve punctuation inside the
            // code and put a space back only where a supplier actually uses one.
            if ($len > 3 && str_starts_with($letters, 'ihr')) {
                $found[] = 'ihr-'.mb_substr($letters, 3).' '.$digits.$end;
            }
            if ($letters === 'crp' && strlen($digits) === 9) {
                $found[] = 'crp-'.$digits[0].' '.substr($digits, 1, 4).' '.substr($digits, 5).$end;
            }
            if ($letters === 'ap' && preg_match('/^(e?)([a-z]+)([0-9]{1,3})$/D', $end, $color)) {
                $found[] = 'a-p'.$digits.$color[1].'-'.$color[2].' '.$color[3];
            }
            if ($letters === 'вит' && preg_match('/^[a-z]{2,3}$/D', $end)) {
                $found[] = 'вит-'.$digits.'-'.$end[0].'-'.substr($end,1);
            }
            if ($letters === 'шкpbgb' && strlen($digits) === 6) {
                $found[] = 'шк-pb-gb-'.substr($digits,0,3).'-'.substr($digits,3);
            }
            for ($cut = min(5, $len); $cut >= 1; --$cut) {
                $start = mb_substr($letters, 0, $cut);
                $body = mb_substr($letters, $cut);
                $found[] = $start.'-'.$body.$digits.$end;
                if ($body !== '') $found[] = $start.'-'.$body.'-'.$digits.$end;
                if (strlen($digits) >= 5) $found[] = $start.'-'.$body.substr($digits, 0, -2).'-'.substr($digits, -2).$end;
                if ($end !== '') {
                    $found[] = $start.'-'.$body.$digits.'-'.$end;
                    $found[] = $start.'-'.$body.$digits.' '.$end;
                }
                if ($body === '' && strlen($digits) >= 5) {
                    $found[] = $start.'-'.substr($digits,0,3).'-'.substr($digits,3).$end;
                    $found[] = $start.'-'.substr($digits,0,4).'-'.substr($digits,4).$end;
                }
            }
            if (preg_match('/^ns[a-z]{0,2}$/D', $letters) && strlen($digits)>=8) {
                $base = $letters.substr($digits,0,3).'-'.substr($digits,3);
                $found[] = $base.$end;
                if ($end !== '') $found[] = $base.' '.$end;
                if ($end !== '') $found[] = $base.'-'.$end;
                $found[] = $letters.substr($digits,0,4).'-'.substr($digits,4).($end !== '' ? '-' : '').$end;
            }
        }
        if (preg_match('/^кр[0-9]/u', $compact)) $compact = 'kr'.mb_substr($compact,2);
        $latin = strtr($compact,['р'=>'p','к'=>'k','с'=>'c','а'=>'a','о'=>'o','т'=>'t','м'=>'m','х'=>'x','е'=>'e','у'=>'y']);
        foreach (array_unique([$latin,strtr($compact,self::keyboards()[1]),strtr($compact,self::keyboards()[3])]) as $value) {
            if (!preg_match('/^([a-z]{1,5})([0-9]{3,12})([a-z]{0,3}[0-9]{0,2})$/D', $value, $m)) continue;
            [, $prefix,$n,$tail] = $m;
            if (isset(self::words()[$prefix])) continue;
            $found[] = $value;
            foreach (['-',' '] as $sep) {
                $found[] = $prefix.$sep.$n.$tail;
                if ($tail !== '') $found[] = $prefix.$sep.$n.$sep.$tail;
                if (strlen($n)===6) $found[] = $prefix.$sep.substr($n,0,3).$sep.substr($n,3).$tail;
                if (strlen($n)===8) $found[] = $prefix.$sep.substr($n,0,6).$sep.substr($n,6).$tail;
            }
        }
        return array_slice(array_values(array_unique(array_map('mb_strtoupper', $found))), 0, 40);
    }
}
