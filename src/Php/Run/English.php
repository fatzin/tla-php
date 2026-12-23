<?php

declare(strict_types=1);

namespace TlaPhp\Php\Run;

/**
 * English plurals as Doctrine's inflector makes them, and Latin letters in ASCII as voku/portable-ascii writes them: what Laravel names
 * tables and slugs with. Both packages have the MIT license; the rules are theirs.
 */
final class English
{
    private const array SINGULAR = [
        '(s)tatuses$' => '\\1\\2tatus',
        '(s)tatus$' => '\\1\\2tatus',
        '(c)ampus$' => '\\1\\2ampus',
        '^(.*)(menu)s$' => '\\1\\2',
        '(quiz)zes$' => '\\1',
        '(matr)ices$' => '\\1ix',
        '(vert|ind)ices$' => '\\1ex',
        '^(ox)en' => '\\1',
        '(alias)(es)*$' => '\\1',
        '(buffal|her|potat|tomat|volcan)oes$' => '\\1o',
        '(alumn|bacill|cact|foc|fung|nucle|radi|stimul|syllab|termin|viri?)i$' => '\\1us',
        '([ftw]ax)es' => '\\1',
        '(analys|ax|cris|test|thes)es$' => '\\1is',
        '(shoe|slave)s$' => '\\1',
        '(o)es$' => '\\1',
        'ouses$' => 'ouse',
        '([^a])uses$' => '\\1us',
        '([m|l])ice$' => '\\1ouse',
        '(x|ch|ss|sh)es$' => '\\1',
        '(m)ovies$' => '\\1\\2ovie',
        '(s)eries$' => '\\1\\2eries',
        '([^aeiouy]|qu)ies$' => '\\1y',
        '([lr])ves$' => '\\1f',
        '(tive)s$' => '\\1',
        '(hive)s$' => '\\1',
        '(drive)s$' => '\\1',
        '(dive)s$' => '\\1',
        '(olive)s$' => '\\1',
        '([^fo])ves$' => '\\1fe',
        '(^analy)ses$' => '\\1sis',
        '(analy|diagno|^ba|(p)arenthe|(p)rogno|(s)ynop|(t)he)ses$' => '\\1\\2sis',
        '(tax)a$' => '\\1on',
        '(c)riteria$' => '\\1riterion',
        '([ti])a(?<!regatta)$' => '\\1um',
        '(p)eople$' => '\\1\\2erson',
        '(m)en$' => '\\1an',
        '(c)hildren$' => '\\1\\2hild',
        '(f)eet$' => '\\1oot',
        '(n)ews$' => '\\1\\2ews',
        'eaus$' => 'eau',
        '^tights$' => 'tights',
        '^shorts$' => 'shorts',
        's$' => '',
    ];

    private const array PLURAL = [
        '(s)tatus$' => '\\1\\2tatuses',
        '(quiz)$' => '\\1zes',
        '^(ox)$' => '\\1\\2en',
        '([m|l])ouse$' => '\\1ice',
        '(matr|vert|ind)(ix|ex)$' => '\\1ices',
        '(x|ch|ss|sh)$' => '\\1es',
        '([^aeiouy]|qu)y$' => '\\1ies',
        '(hive|gulf)$' => '\\1s',
        '(?:([^f])fe|([lr])f)$' => '\\1\\2ves',
        'sis$' => 'ses',
        '([ti])um$' => '\\1a',
        '(tax)on$' => '\\1a',
        '(c)riterion$' => '\\1riteria',
        '(p)erson$' => '\\1eople',
        '(m)an$' => '\\1en',
        '(c)hild$' => '\\1hildren',
        '(f)oot$' => '\\1eet',
        '(buffal|her|potat|tomat|volcan)o$' => '\\1\\2oes',
        '(alumn|bacill|cact|foc|fung|nucle|radi|stimul|syllab|termin|vir)us$' => '\\1i',
        'us$' => 'uses',
        '(alias)$' => '\\1es',
        '(analys|ax|cris|test|thes)is$' => '\\1es',
        's$' => 's',
        '^$' => '',
        '$' => 's',
    ];

    /** The singular and the plural of each. */
    private const array IRREGULAR = [
        'abuse' => 'abuses', 'alga' => 'algae', 'atlas' => 'atlases', 'avalanche' => 'avalanches', 'axis' => 'axes', 'axe' => 'axes', 'beef' => 'beefs',
        'blouse' => 'blouses', 'brother' => 'brothers', 'brownie' => 'brownies', 'cache' => 'caches', 'cafe' => 'cafes', 'canvas' => 'canvases', 'cave' => 'caves',
        'chateau' => 'chateaux', 'child' => 'children', 'cookie' => 'cookies', 'corpus' => 'corpuses', 'cow' => 'cows', 'criterion' => 'criteria',
        'curriculum' => 'curricula', 'curve' => 'curves', 'demo' => 'demos', 'die' => 'dice', 'domino' => 'dominoes', 'echo' => 'echoes', 'emphasis' => 'emphases',
        'epoch' => 'epochs', 'foe' => 'foes', 'foot' => 'feet', 'fungus' => 'fungi', 'ganglion' => 'ganglions', 'gas' => 'gases', 'genie' => 'genies',
        'genus' => 'genera', 'goose' => 'geese', 'graffito' => 'graffiti', 'grave' => 'graves', 'hippopotamus' => 'hippopotami', 'hoax' => 'hoaxes', 'hoof' => 'hoofs',
        'human' => 'humans', 'iris' => 'irises', 'larva' => 'larvae', 'leaf' => 'leaves', 'lens' => 'lenses', 'loaf' => 'loaves', 'man' => 'men', 'medium' => 'media',
        'memorandum' => 'memoranda', 'money' => 'monies', 'mongoose' => 'mongooses', 'motto' => 'mottoes', 'move' => 'moves', 'mythos' => 'mythoi',
        'neurosis' => 'neuroses', 'niche' => 'niches', 'niveau' => 'niveaux', 'nucleus' => 'nuclei', 'numen' => 'numina', 'nursery' => 'nurseries', 'oasis' => 'oases',
        'occiput' => 'occiputs', 'octopus' => 'octopuses', 'opus' => 'opuses', 'ox' => 'oxen', 'passerby' => 'passersby', 'penis' => 'penises', 'person' => 'people',
        'plateau' => 'plateaux', 'runner-up' => 'runners-up', 'safe' => 'safes', 'save' => 'saves', 'sex' => 'sexes', 'sieve' => 'sieves', 'soliloquy' => 'soliloquies',
        'son-in-law' => 'sons-in-law', 'stadium' => 'stadiums', 'syllabus' => 'syllabi', 'testis' => 'testes', 'thief' => 'thieves', 'tooth' => 'teeth',
        'tornado' => 'tornadoes', 'trilby' => 'trilbys', 'turf' => 'turfs', 'valve' => 'valves', 'volcano' => 'volcanoes', 'wave' => 'waves', 'zombie' => 'zombies',
    ];

    /** Patterns of the words that have one form. */
    private const string SAME = '\w+media advice aircraft amoyese art audio baggage bison borghese bream breeches britches buffalo butter cantus carp cattle chassis clippers clothing coal cod
        coitus compensation congoese contretemps coreopsis corps cotton data debris deer diabetes djinn education eland elk emoji equipment evidence faroese feedback
        fish flounder flour foochowese food furniture gallows genevese genoese gilbertese gold headquarters herpes hijinks homework hottentotese impatience information
        innings jackanapes jeans jedi kin kiplingese knowledge kongoese leather love lucchese luggage mackerel Maltese management metadata mews money moose mumps music
        nankingese news nexus niasese nutrition offspring oil patience pekingese piedmontese pincers pistoiese plankton pliers pokemon police polish portuguese
        proceedings progress rabies rain research rhinoceros rice salmon sand sarawakese scissors sea[-\x20]bass series shavese shears sheep siemens silk sms soap
        social\x20media spam species staff sugar swine talent toothpaste traffic travel trousers trout tuna us vermontese vinegar weather wenchowese wheat whiting
        wildebeest wood wool yengeese';
    private const string SAME_IN_SINGULAR = '.*ss clothes data fascia fuchsia galleria mafia militia pants petunia sepia trivia utopia';
    private const string SAME_IN_PLURAL = 'people trivia \w+ware$ media';

    private const array ASCII = [
        'A' => 'ÁÄÀÂÃÅǺĂǍĄĀẢẠẮẰẲẴẶẤẦẨẪẬȺȦ', 'a' => 'áäàâãåǻăǎªąāảạắằẳẵặấầẩẫậȧ', 'E' => 'ÉËÈÊĔĖĒĚĘẺẼẸẾỀỂỄỆƏȨɆ', 'e' => 'éëèêĕėēěęẻẽẹếềểễệȩɇ', 'I' => 'ÍÏÌÎĨĬǏĮİĪỈỊƗ',
        'i' => 'íïìîĩĭǐįıīỉị', 'O' => 'ÓÖÒÔÕŌŎǑŐƠØǾỎỌỐỒỔỖỘỚỜỞỠỢǪƟȮ', 'o' => 'óöòôõōŏǒőơøǿºỏọốồổỗộớờởỡợǫȯ', 'U' => 'ÚÜÙÛŨŬŰŲƯǓǕǗǙǛŮŪỦỤỨỪỬỮỰɄƱ',
        'u' => 'úüùûũŭűųưǔǖǘǚǜůūủụứừửữự', 'Y' => 'ÝŸŶỲỶỸỴɎẎȲ', 'y' => 'ýÿŷỳỷỹỵɏẏȳ', 'ae' => 'æǽ', 'AE' => 'ÆǼ', 'C' => 'ĈĊÇČĆȻ', 'c' => 'çĉċčćȼ¢', 'D' => 'ÐĐĎ₫',
        'd' => 'ðđď', 'f' => 'ƒ', 'G' => 'ĜĠĞĢ', 'g' => 'ĝġğģ', 'H' => 'ĤĦ', 'h' => 'ĥħ', 'IJ' => 'Ĳ', 'ij' => 'ĳ', 'J' => 'ĴɈ', 'j' => 'ĵɉǰ', 'L' => 'ĹĽĿŁĻȽḶ',
        'l' => 'ĺľŀłļƚḷ', 'N' => 'ÑŇŃŅŊǸṄṆ₦', 'n' => 'ñŉňńņŋǹṅṇ', 'OE' => 'Œ', 'oe' => 'œ', 'R' => 'ŔŖŘ', 'r' => 'ŕŗř', 'S' => 'ŜȘŞŠŚṠṢ', 's' => 'ŝșſşšśṡṣ',
        'T' => 'ŢȚŦŤȾṪṬ₮', 'TH' => 'Þ', 't' => 'ţțŧťẗṫṭ', 'th' => 'þ', 'W' => 'ŴẀẂẄ₩', 'w' => 'ŵẁẃẅ', 'Z' => 'ŽŹŻẐƵẒ', 'z' => 'žźżẑƶẓ', 'DZ' => 'Ǳ', 'Dz' => 'ǲ',
        'dz' => 'ǳ', 'LJ' => 'Ǉ', 'Lj' => 'ǈ', 'lj' => 'ǉ', 'NJ' => 'Ǌ', 'Nj' => 'ǋ', 'nj' => 'ǌ', 'k' => 'ķĶĸ', 'ss' => 'ß', 'SS' => 'ẞ', '1' => '¹₁', '2' => '²₂',
        '3' => '³₃', '4' => '⁴₄', '5' => '⁵₅', '6' => '⁶₆', '7' => '⁷₇', '8' => '⁸₈', '9' => '⁹₉', '0' => '₀', 'db' => 'ȸ', 'qp' => 'ȹ', 'B' => 'Ɓ',
        ' ' => "\u{00A0}\u{2000}\u{2001}\u{2002}\u{2003}\u{2004}\u{2005}\u{2006}\u{2007}\u{2008}\u{2009}\u{200A}\u{2028}\u{2029}\u{200B}\u{202F}\u{205F}", '<<' => '«',
        '>>' => '»', '\'' => '‘’‚‛‹›', '"' => '“”„‟', '-' => '–—', '...' => '…', 'EUR' => '€', 'Cr' => '₢', 'Fr.' => '₣', 'PS' => '£', 'L.' => '₤', 'M' => 'ℳ',
        'mil' => '₥', 'Pts' => '₧', 'Rs' => '₨₹', 'NS' => '₪', 'KZT' => '₸', 'K' => '₭', 'TL' => '₺', 'AZN' => '₼', 'Dr' => '₯', 'PYG' => '₲', 'GEL' => '₾', 'ARA' => '₳',
        'UAH' => '₴', 'RUB' => '₽', 'GHS' => '₵', 'CL' => '₡', 'YEN' => '¥', 'ECU' => '₠', '$?' => '¤',
    ];

    /** Letters that have an answer in ASCII too, which this table does not hold. */
    private const string OTHER_LETTERS = '/[\x{0300}-\x{036F}\x{0200}-\x{06FF}\x{0900}-\x{09FF}\x{0A80}-\x{0AFF}\x{0B80}-\x{0BFF}\x{0D80}-\x{0E7F}\x{1000}-\x{10FF}\x{1680}-\x{16FF}\x{1780}-\x{17FF}\x{1D00}-\x{1D7F}\x{1F00}-\x{1FFF}\x{2C00}-\x{2C7F}\x{3000}-\x{307F}\x{5100}-\x{51FF}\x{A600}-\x{A67F}\x{A700}-\x{A7FF}\x{FB00}-\x{FB7F}\x{FD80}-\x{FDFF}\x{FF80}-\x{FFFF}\x{1F600}-\x{1F67F}]/u';

    /** @var array<string, string>|null */
    private static ?array $letters = null;

    public static function pluralize(string $word): string
    {
        return self::inflect($word, self::SAME_IN_PLURAL, self::IRREGULAR, self::PLURAL);
    }

    public static function singularize(string $word): string
    {
        return self::inflect($word, self::SAME_IN_SINGULAR, array_flip(self::IRREGULAR), self::SINGULAR);
    }

    /** Null when the text has letters that are not in the table. */
    public static function toAscii(string $text): ?string
    {
        if (preg_match('/[^\x20-\x7E]/', $text) !== 1) {
            return $text;
        }
        if (self::$letters === null) {
            self::$letters = [];
            foreach (self::ASCII as $ascii => $letters) {
                foreach (preg_split('//u', $letters, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $letter) {
                    self::$letters[$letter] = (string) $ascii;
                }
            }
        }
        if (preg_match(self::OTHER_LETTERS, $text) !== 0) {
            return null;
        }
        return (string) preg_replace('/[^\x20-\x7E]/', '', str_replace(["\r\n", "\n", "\r", "\t"], ' ', strtr($text, self::$letters)));
    }

    /**
     * @param array<string, string> $irregular
     * @param array<string, string> $rules
     */
    private static function inflect(string $word, string $same, array $irregular, array $rules): string
    {
        $patterns = implode('|', preg_split('/\s+/', self::SAME . ' ' . $same) ?: []);
        if ($word === '' || preg_match("/^(?:{$patterns})$/i", $word) === 1) {
            return $word;
        }
        $lower = strtolower($word);
        if (isset($irregular[$lower])) {
            return $lower[0] !== $word[0] ? ucfirst($irregular[$lower]) : $irregular[$lower];
        }
        foreach ($rules as $pattern => $replacement) {
            if (preg_match("/{$pattern}/i", $word) === 1) {
                return (string) preg_replace("/{$pattern}/i", $replacement, $word);
            }
        }
        return $word;
    }
}
