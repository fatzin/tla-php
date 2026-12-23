<?php

function tell(callable $do): void
{
    try {
        var_dump($do());
    } catch (Throwable $error) {
        echo get_class($error), ': ', $error->getMessage(), "\n";
    }
}

mb_regex_encoding('UTF-8');
var_dump(mb_ereg('(\w+)-(\d+)?', 'año-12', $found), $found, mb_split('\s*,\s*', 'a , é,c'));
echo mb_ereg_replace_callback('[aé]', fn ($match) => strtoupper("<{$match[0]}>"), 'banané'), "\n";
var_dump(mb_ereg_search_init('one two', '\w+'), mb_ereg_search_regs(), mb_ereg_search_pos());
tell(fn () => mb_ereg('', 'a'));
tell(fn () => mb_regex_encoding('none'));

class Card
{
    public string $name = "S\xe3o Paulo";
    public $inner = ["\xe9", 5];
}
$card = new Card();
$list = ["\xe7", ['deep' => "\xf5"]];
var_dump(mb_convert_variables('UTF-8', 'ISO-8859-1', $card, $list), $card, $list);
$round = [];
$round[] = &$round;
var_dump(mb_convert_variables('UTF-8', 'UTF-8', $round));
tell(fn () => mb_convert_variables('UTF-8', [], $card));
tell(fn () => mb_send_mail("a\0b", 'x', 'y'));
var_dump(mb_language(), mb_http_input('I'), mb_http_output(), count(mb_get_info()), mb_get_info('language'), mb_detect_order());
mb_parse_str('a[]=1&b=%C3%A9', $parsed);
print_r($parsed);
var_dump(ini_set('mbstring.language', 'Japanese'), mb_language(), ini_get('mbstring.language'), ini_set('mbstring.substitute_character', 'none'));
echo mb_convert_encoding("a\xffb", 'UTF-8', 'UTF-8'), ' ', mb_decode_numericentity('&#233;&#xe7;', [0x80, 0xffff, 0, 0xffff]), "\n";

class Level implements JsonSerializable
{
    public function __construct(private int $left) {}

    public function jsonSerialize(): mixed
    {
        echo "asked {$this->left}\n";
        return $this->left === 0 ? $this : ['next' => new Level($this->left - 1)];
    }
}
enum Suit
{
    case Hearts;
}
enum Size: string
{
    case Small = 's';
}
class Loop
{
    public $self;
    protected $hidden = 1;
}
$loop = new Loop();
$loop->self = $loop;
echo json_encode(new Level(2)), "\n";
var_dump(json_encode(["\xff" => new Level(1), 'x' => new Level(0)]), json_last_error_msg());
var_dump(json_encode($loop), json_last_error_msg(), json_encode([$loop, 1], JSON_PARTIAL_OUTPUT_ON_ERROR));
var_dump(json_encode(Size::Small), json_encode(Suit::Hearts), json_last_error_msg(), json_encode([[1]], 0, 1), json_last_error());
tell(fn () => json_encode(NAN, JSON_THROW_ON_ERROR));
tell(fn () => json_encode([Suit::Hearts], JSON_THROW_ON_ERROR));
tell(fn () => json_decode('[1', false, 512, JSON_THROW_ON_ERROR));
var_dump(json_decode('{"a":{"b":[{}]},"c":1}'));

var_dump(preg_replace_callback_array(['/a/' => fn ($match) => 'b', '/b/' => 'mark'], ['aab', 'cab'], -1, $count), $count);
function mark(array $match): string
{
    return "[{$match[0]}]";
}
tell(fn () => preg_replace_callback_array(['/a/' => 'missing'], 'a'));
tell(fn () => preg_replace_callback_array(['mark'], 'a'));
tell(fn () => preg_replace_callback_array(['a' => 'mark'], 'a'));
tell(fn () => preg_replace_callback('/a/', 'mark', [new stdClass()]));
ini_set('pcre.backtrack_limit', '2');
ini_set('pcre.jit', '0');
var_dump(preg_match('/.*\d/', 'abcdefgh1x'), preg_last_error_msg());
var_dump(ini_set('date.timezone', 'Asia/Tokyo'), date('H:i', 0), date_default_timezone_set('America/Lima'), ini_set('date.timezone', 'Europe/Paris'), date('H:i', 0));
$round = ['x'];
$round[] = &$round;
var_dump(mb_check_encoding($round), mb_convert_encoding([new stdClass()], 'UTF-8'));
foreach ([new stdClass(), [new stdClass()], 5] as $subject) {
    tell(fn () => preg_replace_callback('/a/', 'mark', $subject));
    tell(fn () => preg_replace_callback_array(['/5/' => 'mark'], $subject));
}
tell(fn () => preg_replace_callback(new stdClass(), 'mark', 'a'));
