<?php

namespace Ryra\Core\ValidatedDTO\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Ryra\Core\App;
use Ryra\Core\Collection\Collection;
use Ryra\Core\Date\Date;
use Ryra\Core\Http\File\File;
use Ryra\Core\Http\File\UploadedFile;
use Ryra\Core\ValidatedDTO\Field;
use Ryra\Core\ValidatedDTO\MimeTypeGuesser;
use Ryra\Core\ValidatedDTO\Property;
use Ryra\Core\ValidatedDTO\Rule;
use Ryra\Core\ValidatedDTO\Rules\Bail;
use Ryra\Core\ValidatedDTO\Rules\Equals;
use Ryra\Core\ValidatedDTO\Rules\IsAccepted;
use Ryra\Core\ValidatedDTO\Rules\IsAlpha;
use Ryra\Core\ValidatedDTO\Rules\IsAlphaDash;
use Ryra\Core\ValidatedDTO\Rules\IsAlphaNum;
use Ryra\Core\ValidatedDTO\Rules\IsAlphaSpaces;
use Ryra\Core\ValidatedDTO\Rules\IsBase64;
use Ryra\Core\ValidatedDTO\Rules\IsBefore;
use Ryra\Core\ValidatedDTO\Rules\IsBeforeOrEqual;
use Ryra\Core\ValidatedDTO\Rules\IsBoolean;
use Ryra\Core\ValidatedDTO\Rules\IsCSSColor;
use Ryra\Core\ValidatedDTO\Rules\IsDate;
use Ryra\Core\ValidatedDTO\Rules\IsDateString;
use Ryra\Core\ValidatedDTO\Rules\IsDistinct;
use Ryra\Core\ValidatedDTO\Rules\IsEmail;
use Ryra\Core\ValidatedDTO\Rules\IsEnum;
use Ryra\Core\ValidatedDTO\Rules\IsExtension;
use Ryra\Core\ValidatedDTO\Rules\IsFile;
use Ryra\Core\ValidatedDTO\Rules\IsFloat;
use Ryra\Core\ValidatedDTO\Rules\IsGreaterThan;
use Ryra\Core\ValidatedDTO\Rules\IsGreaterThanOrEqual;
use Ryra\Core\ValidatedDTO\Rules\IsHexadecimal;
use Ryra\Core\ValidatedDTO\Rules\IsImage;
use Ryra\Core\ValidatedDTO\Rules\IsIn;
use Ryra\Core\ValidatedDTO\Rules\IsIP;
use Ryra\Core\ValidatedDTO\Rules\IsIPv4;
use Ryra\Core\ValidatedDTO\Rules\IsIPv6;
use Ryra\Core\ValidatedDTO\Rules\IsInteger;
use Ryra\Core\ValidatedDTO\Rules\IsJson;
use Ryra\Core\ValidatedDTO\Rules\IsLatLong;
use Ryra\Core\ValidatedDTO\Rules\IsLatitude;
use Ryra\Core\ValidatedDTO\Rules\IsLongitude;
use Ryra\Core\ValidatedDTO\Rules\IsList;
use Ryra\Core\ValidatedDTO\Rules\IsLowercase;
use Ryra\Core\ValidatedDTO\Rules\IsMacAddress;
use Ryra\Core\ValidatedDTO\Rules\IsMap;
use Ryra\Core\ValidatedDTO\Rules\IsMimeType;
use Ryra\Core\ValidatedDTO\Rules\IsNotEmpty;
use Ryra\Core\ValidatedDTO\Rules\IsNotIn;
use Ryra\Core\ValidatedDTO\Rules\IsNotRegex;
use Ryra\Core\ValidatedDTO\Rules\IsNumeric;
use Ryra\Core\ValidatedDTO\Rules\IsOptional;
use Ryra\Core\ValidatedDTO\Rules\IsPassword;
use Ryra\Core\ValidatedDTO\Rules\IsPhone;
use Ryra\Core\ValidatedDTO\Rules\IsPositive;
use Ryra\Core\ValidatedDTO\Rules\IsRegex;
use Ryra\Core\ValidatedDTO\Rules\IsRequired;
use Ryra\Core\ValidatedDTO\Rules\IsRequiredWhen;
use Ryra\Core\ValidatedDTO\Rules\IsSize;
use Ryra\Core\ValidatedDTO\Rules\IsStartsWith;
use Ryra\Core\ValidatedDTO\Rules\IsString;
use Ryra\Core\ValidatedDTO\Rules\IsUploadedFile;
use Ryra\Core\ValidatedDTO\Rules\IsUppercase;
use Ryra\Core\ValidatedDTO\Rules\IsUrl;
use Ryra\Core\ValidatedDTO\Rules\IsUUID;
use Ryra\Core\ValidatedDTO\Rules\IsVideo;
use Ryra\Core\ValidatedDTO\Rules\Max;
use Ryra\Core\ValidatedDTO\Rules\Min;
use Symfony\Component\Uid\Uuid;

enum RuleSuit: string
{
    case Hearts = 'H';
    case Spades = 'S';
}

enum RulePure
{
    case One;
}

enum RuleLevel: int
{
    case Low = 1;
}

/** Tests of single rules, without going through a DTO. */
class RulesTest extends TestCase
{
    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';

    /** @var string[] */
    private array $files = [];

    protected function tearDown(): void
    {
        \array_map('unlink', $this->files);
        $this->files = [];

        parent::tearDown();
    }

    private function check(Rule $rule, mixed $value, array $values = []): bool
    {
        return $rule->check($value, $values, new Property('field'));
    }

    /** Run the rule and return the value it leaves behind. */
    private function transformed(Rule $rule, mixed $value): mixed
    {
        $values = [];
        $this->assertTrue($rule->check($value, $values, new Property('field')));

        return $value;
    }

    private function path(string $content): string
    {
        $path = \tempnam(\sys_get_temp_dir(), 'dto');
        \file_put_contents($path, $content);

        return $this->files[] = $path;
    }

    private function upload(string $content, string $name, string $clientType, int $error = \UPLOAD_ERR_OK): UploadedFile
    {
        return new UploadedFile($this->path($content), $name, $clientType, $error, true);
    }

    private function png(string $name = 'a.png'): UploadedFile
    {
        return $this->upload(\base64_decode(self::PNG), $name, 'image/png');
    }

    private function fakePng(): UploadedFile
    {
        return $this->upload('<?php echo 1;', 'a.png', 'image/png');
    }

    private function mp4(string $name = 'a.mp4', int $error = \UPLOAD_ERR_OK): UploadedFile
    {
        return $this->upload("\x00\x00\x00\x18ftypmp42\x00\x00\x00\x00mp42isom", $name, 'video/mp4', $error);
    }

    // ── Values accepted / rejected ─────────────────────────────────────────────

    public static function ruleCases(): iterable
    {
        $cases = [
            // rule, value, expected, other values
            'before date'               => [new IsBefore('2024-06-01'), '2024-05-31', true],
            'before: equal date'        => [new IsBefore('2024-06-01'), '2024-06-01', false],
            'before: later date'        => [new IsBefore('2024-06-01'), '2024-06-02', false],
            'before: not a date'        => [new IsBefore('2024-06-01'), 'hello', false],
            'before: null'              => [new IsBefore('2024-06-01'), null, false],
            'before: blank'             => [new IsBefore('2024-06-01'), ' ', false],
            'before relative date'      => [new IsBefore('now'), '2000-01-01', true],
            'before field'              => [new IsBefore('end'), '2024-01-01', true, ['end' => '2024-01-02']],
            'before field: later'       => [new IsBefore('end'), '2024-01-03', false, ['end' => '2024-01-02']],
            'before field: null'        => [new IsBefore('end'), '2024-01-03', false, ['end' => null]],
            'before: unknown field'     => [new IsBefore('not_a_field'), '2024-01-03', false],
            'before nested field'       => [new IsBefore('a.end'), '2024-01-01', true, ['a' => ['end' => '2024-01-02']]],
            'before with format'        => [new IsBefore('end', format: 'd/m/Y'), '05/01/2024', true, ['end' => '01/02/2024']],
            'before: wrong format'      => [new IsBefore('end', format: 'd/m/Y'), '2024-01-05', false, ['end' => '01/02/2024']],
            'before: date object'       => [new IsBefore('2024-06-01'), new \DateTime('2024-01-01'), true],
            'before or equal: equal'    => [new IsBeforeOrEqual('2024-06-01'), '2024-06-01', true],
            'before or equal: before'   => [new IsBeforeOrEqual('2024-06-01'), '2024-05-01', true],
            'before or equal: later'    => [new IsBeforeOrEqual('2024-06-01'), '2024-06-02', false],
            'before or equal: format'   => [new IsBeforeOrEqual('end', format: 'd/m/Y'), '01/02/2024', true, ['end' => '01/02/2024']],

            'date: leap day'            => [new IsDate(), '2024-02-29', true],
            'date: impossible day'      => [new IsDate(), '2024-02-30', false],
            'date: impossible month'    => [new IsDate(), '2024-13-01', false],
            'date: impossible time'     => [new IsDate('H:i'), '25:00', false],
            'date string: impossible'   => [new IsDateString(), '2024-02-30', false],
            'date string: leap day'     => [new IsDateString(), '2024-02-29T10:00:00Z', true],
            'date string: bad time'     => [new IsDateString(), '2024-02-29T25:00', false],
            'date string: not string'   => [new IsDateString(), 20240229, false],

            'phone: national'           => [new IsPhone('VN'), '0912345678', true],
            'phone: lowercase region'   => [new IsPhone('vn'), '0912345678', true],
            'phone: international'      => [new IsPhone(), '+84912345678', true],
            'phone: no region'          => [new IsPhone(), '0912345678', false],
            'phone: too short'          => [new IsPhone('VN'), '123', false],
            'phone: text'               => [new IsPhone('VN'), 'abc', false],
            'phone: empty'              => [new IsPhone('VN'), '', false],
            'phone: array'              => [new IsPhone('VN'), ['0912345678'], false],

            'distinct: null'            => [new IsDistinct(), null, false],
            'distinct: string'          => [new IsDistinct(), 'abc', false],
            'distinct: empty'           => [new IsDistinct(), [], true],
            'distinct: floats'          => [new IsDistinct(), [1.5, 2.5], true],
            'distinct: same floats'     => [new IsDistinct(), [1.5, 1.5], false],
            'distinct: arrays'          => [new IsDistinct(), [[1], [2]], true],
            'distinct: same arrays'     => [new IsDistinct(), [[1], [1]], false],
            'distinct strict: same'     => [new IsDistinct(strict: true), [1, 2, 1], false],
            'distinct: letter case'     => [new IsDistinct(), ['É', 'é'], true],
            'distinct: ignore case'     => [new IsDistinct(ignoreCase: true), ['É', 'é'], false],

            'regex: array'              => [new IsRegex('/a/'), ['a'], false],
            'regex: object'             => [new IsRegex('/a/'), new \stdClass(), false],
            'regex: integer'            => [new IsRegex('/^\d+$/'), 12, true],
            'not regex: array'          => [new IsNotRegex('/a/'), ['b'], false],
            'not regex: null'           => [new IsNotRegex('/a/'), null, true],

            'enum: only'                => [new IsEnum(RuleSuit::class, only: [RuleSuit::Hearts]), 'H', true],
            'enum: not in only'         => [new IsEnum(RuleSuit::class, only: [RuleSuit::Hearts]), 'S', false],
            'enum: except'              => [new IsEnum(RuleSuit::class, except: [RuleSuit::Hearts]), 'H', false],
            'enum: not in except'       => [new IsEnum(RuleSuit::class, except: [RuleSuit::Hearts]), 'S', true],
            'enum: array'               => [new IsEnum(RuleSuit::class), ['H'], false],
            'int enum: numeric string'  => [new IsEnum(RuleLevel::class), '1', true],
            'int enum: text'            => [new IsEnum(RuleLevel::class), 'abc', false],

            'equals: loose'             => [new Equals('other'), '1', true, ['other' => 1]],
            'equals: strict'            => [new Equals('other', strict: true), '1', false, ['other' => 1]],
            'in: loose'                 => [new IsIn([1, 2]), '1', true],
            'in: strict'                => [new IsIn([1, 2], strict: true), '1', false],
            'not in: loose'             => [new IsNotIn([1, 2]), '1', false],
            'not in: strict'            => [new IsNotIn([1, 2], strict: true), '1', true],
            'email: precise'            => [new IsEmail(precise: true), 'a.b@example.com', true],
            'email: precise rejects'    => [new IsEmail(precise: true), 'a@b@example.com', false],
            'starts with: any case'     => [new IsStartsWith('HTTP', caseSensitive: false), 'https://a', true],
            'starts with: no match'     => [new IsStartsWith('ftp', caseSensitive: false), 'https://a', false],
            'starts with: not string'   => [new IsStartsWith('1'), 12, false],

            'min: integer'              => [new Min(5), 5, true],
            'min: smaller integer'      => [new Min(5), 4, false],
            'min: zero'                 => [new Min(1), 0, false],
            'min: zero string'          => [new Min(1), '0', false],
            'min: below one'            => [new Min(1), '0.5', false],
            'min: zero allowed'         => [new Min(0), 0, true],
            'min: leading zero length'  => [new Min(4), '0012', true],
            'min: array'                => [new Min(2), [1, 2], true],
            'min: small array'          => [new Min(2), [1], false],
            'min: null'                 => [new Min(1), null, false],
            'max: integer'              => [new Max(5), 5, true],
            'max: greater integer'      => [new Max(5), 6, false],
            'max: leading zero length'  => [new Max(4), '0012', true],
            'max: array'                => [new Max(1), [1, 2], false],
            'max: null'                 => [new Max(1), null, true],

            'greater: longer string'    => [new IsGreaterThan('other'), 'abc', true, ['other' => 'ab']],
            'greater: same length'      => [new IsGreaterThan('other'), 'ab', false, ['other' => 'cd']],
            'greater: bigger array'     => [new IsGreaterThan('other'), [1, 2], true, ['other' => [1]]],
            'greater: missing other'    => [new IsGreaterThan('other'), 1, false],
            'greater: mixed types'      => [new IsGreaterThan('other'), [1], false, ['other' => 'a']],
            'gte: same length'          => [new IsGreaterThanOrEqual('other'), 'ab', true, ['other' => 'cd']],
            'gte: same count'           => [new IsGreaterThanOrEqual('other'), [1], true, ['other' => [2]]],
            'gte: missing other'        => [new IsGreaterThanOrEqual('other'), 1, false],
            'gte: mixed types'          => [new IsGreaterThanOrEqual('other'), [1], false, ['other' => 'a']],

            'css: hsl'                  => [new IsCSSColor(), 'hsl(120, 50%, 50%)', true],
            'css: not string'           => [new IsCSSColor(), 123, false],
            'not empty: array'          => [new IsNotEmpty(), [1], true],
            'not empty: empty array'    => [new IsNotEmpty(), [], false],
            'not empty: zero'           => [new IsNotEmpty(), 0, true],
            'not empty: null'           => [new IsNotEmpty(), null, false],
            'boolean: null'             => [new IsBoolean(), null, false],
            'alpha dash: array'         => [new IsAlphaDash(), [], false],
            'alpha num: array'          => [new IsAlphaNum(), [], false],
            'alpha spaces: integer'     => [new IsAlphaSpaces(), 1, false],
            'base64: integer'           => [new IsBase64(), 1, false],
            'mac: integer'              => [new IsMacAddress(), 1, false],
            'lowercase: integer'        => [new IsLowercase(), 1, false],
            'uppercase: integer'        => [new IsUppercase(), 1, false],
            'size: other types'         => [new IsSize(5), null, true],
            'uuid: not string'          => [new IsUUID(), 1, false],
            'before: lone letter'       => [new IsBefore('2099-01-01'), 'a', false],
            'before: relative value'    => [new IsBefore('2099-01-01'), 'tomorrow', false],
            'before: time only'         => [new IsBefore('2099-01-01'), '10:00', false],
            'before: impossible value'  => [new IsBefore('2099-01-01'), '2024-02-30', false],
            'before: null byte'         => [new IsBefore('2099-01-01', format: 'Y'), "2024\0", false],
            'date: null byte'           => [new IsDate(), "2024-01-01\0", false],

            'alpha: newline'            => [new IsAlpha(), "abc\n", false],
            'alpha dash: newline'       => [new IsAlphaDash(), "abc\n", false],
            'alpha num: newline'        => [new IsAlphaNum(), "abc\n", false],
            'base64: newline'           => [new IsBase64(), "YWJj\n", false],
            'hexadecimal: newline'      => [new IsHexadecimal(), "ff\n", false],
            'mac: newline'              => [new IsMacAddress(), "00:1A:2B:3C:4D:5E\n", false],
            'lat long: newline'         => [new IsLatLong(), "10.5,106.6\n", false],
            'date string: newline'      => [new IsDateString(), "2024-01-01\n", false],
            'email: newline'            => [new IsEmail(), "a@example.com\n", false],
            'precise email: newline'    => [new IsEmail(precise: true), "a@example.com\n", false],
            'url: newline'              => [new IsUrl(), "https://example.com\n", false],

            'in: true is not a text'    => [new IsIn(['admin']), true, false],
            'in: null is not zero'      => [new IsIn([0]), null, false],
            'in: null and empty'        => [new IsIn(['']), null, true],
            'in: true and one'          => [new IsIn(['1']), true, true],
            'in: text is not true'      => [new IsIn([true]), 'yes', false],
            'in: object'                => [new IsIn([1]), new \stdClass(), false],
            'in: array and true'        => [new IsIn([true]), ['a'], false],
            'not in: object'            => [new IsNotIn([1]), new \stdClass(), true],
            'equals: true and text'     => [new Equals('other'), true, false, ['other' => 'secret']],
            'equals: both missing'      => [new Equals('other'), null, true],
            'equals: null and empty'    => [new Equals('other'), null, true, ['other' => '']],
            'equals: arrays'            => [new Equals('other'), [1], true, ['other' => [1]]],

            'integer: boolean'          => [new IsInteger(), true, false],
            'float: boolean'            => [new IsFloat(), true, false],
            'boolean: object'           => [new IsBoolean(), new \stdClass(), false],
            'json: zero'                => [new IsJson(), '0', true],
            'not regex: invalid utf8'   => [new IsNotRegex('/script/u'), "<script>\xff", false],
            'starts with: unicode case' => [new IsStartsWith('Đ', caseSensitive: false), 'đà', true],
            'css: short hex with alpha' => [new IsCSSColor(), '#abcd', true],

            'min: object'               => [new Min(0), new \stdClass(), false],
            'max: object'               => [new Max(5), new \stdClass(), false],
            'min: text length'          => [new Min(2), 'đà', true],
            'size: float'               => [new IsSize(1.5), 1.5, true],
            'size: other float'         => [new IsSize(3), 1.5, false],
            'size: object'              => [new IsSize(3), new \stdClass(), false],

            // Names of PHP functions are plain field names.
            'required when: time'       => [new IsRequiredWhen('time', ['x']), null, true, ['time' => 'y']],
            'required when: date'       => [new IsRequiredWhen('date', ['x']), null, true, ['date' => 'y']],
            'required when: end'        => [new IsRequiredWhen('end', ['x']), null, false, ['end' => 'x']],
            'uuid: unknown version'     => [new IsUUID(2), '6ba7b810-9dad-41d1-80b4-00c04fd430c8', false],
        ];

        foreach ($cases as $name => $case) {
            yield $name => $case;
        }
    }

    #[DataProvider('ruleCases')]
    public function test_rule(Rule $rule, mixed $value, bool $expected, array $values = []): void
    {
        $this->assertSame($expected, $this->check($rule, $value, $values));
    }

    public function test_isUUID_checks_every_version(): void
    {
        $namespace = Uuid::fromString(Uuid::NAMESPACE_DNS);
        $uuids = [
            IsUUID::V1 => Uuid::v1(),
            IsUUID::V3 => Uuid::v3($namespace, 'a'),
            IsUUID::V4 => Uuid::v4(),
            IsUUID::V5 => Uuid::v5($namespace, 'a'),
            IsUUID::V6 => Uuid::v6(),
            IsUUID::V7 => Uuid::v7(),
            IsUUID::V8 => Uuid::fromString('320c3d4d-cc00-875b-8ec9-32d5f69181c0'),
        ];

        foreach ($uuids as $version => $_) {
            foreach ($uuids as $actual => $uuid) {
                $this->assertSame($version === $actual, $this->check(new IsUUID($version), (string) $uuid));
            }
        }
    }

    public function test_isEnum_rejects_invalid_configuration(): void
    {
        $configurations = [
            fn() => new IsEnum('NotAnEnum'),
            fn() => new IsEnum(RulePure::class),
            fn() => new IsEnum(RuleSuit::class, only: ['H']),
            fn() => new IsEnum(RuleSuit::class, except: ['H']),
        ];

        foreach ($configurations as $configuration) {
            try {
                $configuration();
                $this->fail('Expected InvalidArgumentException');
            } catch (\InvalidArgumentException $e) {
                $this->assertNotEmpty($e->getMessage());
            }
        }
    }

    // ── Transform ──────────────────────────────────────────────────────────────

    public function test_transform_option_changes_the_value(): void
    {
        $this->assertSame(5, $this->transformed(new IsInteger(transform: true), '5'));
        $this->assertSame(1.5, $this->transformed(new IsFloat(transform: true), '1.5'));
        $this->assertTrue($this->transformed(new IsBoolean(transform: true), '1'));
        $this->assertSame('abc', $this->transformed(new IsLowercase(transform: true), 'ABC'));
        $this->assertSame('ABC', $this->transformed(new IsUppercase(transform: true), 'abc'));
        $this->assertSame(RuleSuit::Hearts, $this->transformed(new IsEnum(RuleSuit::class, transform: true), 'H'));
        $this->assertEquals((object) ['a' => 1], $this->transformed(new IsJson(transform: true), '{"a":1}'));

        $date = $this->transformed(new IsDate(transform: true), '2024-02-29');
        $this->assertInstanceOf(Date::class, $date);
        $this->assertSame('2024-02-29 00:00:00', $date->format('Y-m-d H:i:s'), 'the current time is not added');

        $date = $this->transformed(new IsDate('Y-m-d H:i', transform: true), '2024-02-29 10:20');
        $this->assertSame('2024-02-29 10:20', $date->format('Y-m-d H:i'));
    }

    public function test_rules_without_transform_keep_the_value(): void
    {
        $this->assertSame('5', $this->transformed(new IsInteger(), '5'));
        $this->assertSame('{"a":1}', $this->transformed(new IsJson(), '{"a":1}'));
        $this->assertSame(' red ', $this->transformed(new IsCSSColor(), ' red '));
        $this->assertSame(['A', 'b'], $this->transformed(new IsDistinct(ignoreCase: true), ['A', 'b']));
    }

    // ── Files ──────────────────────────────────────────────────────────────────

    public function test_isFile_only_accepts_uploads(): void
    {
        $this->assertTrue($this->check(new IsFile(), $this->png()));
        $this->assertFalse($this->check(new IsFile(), '/tmp/a.png'));
        $this->assertTrue((new Property('f', [IsFile::class => new IsFile()]))->hasRule(IsFile::class));
    }

    public function test_isRequired_on_a_file_property_needs_an_upload(): void
    {
        $property = new Property('f', [IsFile::class => new IsFile()]);
        $values = [];
        $upload = $this->png();
        $text = 'a.png';

        $this->assertTrue((new IsRequired())->check($upload, $values, $property));
        $this->assertFalse((new IsRequired())->check($text, $values, $property));
    }

    public function test_isImage_checks_the_content_and_not_the_client_type(): void
    {
        $this->assertTrue($this->check(new IsImage(), $this->png()));
        $this->assertTrue($this->check(new IsImage(), $this->path(\base64_decode(self::PNG))));
        $this->assertFalse($this->check(new IsImage(), $this->fakePng()));
        $this->assertFalse($this->check(new IsImage(), '/does/not/exist.png'));
        $this->assertFalse($this->check(new IsImage(), null));
    }

    public function test_isImage_accepts_the_documented_formats(): void
    {
        foreach (['imagejpeg', 'imagepng', 'imagebmp', 'imagegif', 'imagewebp'] as $encoder) {
            \ob_start();
            $encoder(\imagecreatetruecolor(2, 2));
            $this->assertTrue($this->check(new IsImage(), $this->path(\ob_get_clean())), $encoder);
        }

        $svg = '<?xml version="1.0"?><svg xmlns="http://www.w3.org/2000/svg"></svg>';
        $this->assertTrue($this->check(new IsImage(), $this->path($svg)), 'svg');
    }

    public function test_isMimeType_checks_the_content_and_not_the_client_type(): void
    {
        $rule = new IsMimeType(['image/png']);

        $this->assertTrue($this->check($rule, $this->png()));
        $this->assertFalse($this->check($rule, $this->fakePng()));
        $this->assertFalse($this->check($rule, '/does/not/exist.png'));
        $this->assertFalse($this->check($rule, null));
        $this->assertStringContainsString('image/png', $rule->message(null, 'avatar'));
    }

    public function test_isExtension_uses_the_original_name_of_an_upload(): void
    {
        $rule = new IsExtension(['.PNG', 'jpg']);

        $this->assertTrue($this->check($rule, $this->png('photo.Png')));
        $this->assertFalse($this->check($rule, $this->png('photo.php')));
        $this->assertTrue($this->check($rule, 'photo.jpg'));
        $this->assertFalse($this->check($rule, 'photo'));
        $this->assertFalse($this->check($rule, null));
        $this->assertFalse($this->check($rule, ['a.png']));
        $this->assertSame('The avatar must be a png,jpg file.', $rule->message(null, 'avatar'));
    }

    public function test_isUploadedFile(): void
    {
        $size = \strlen(\base64_decode(self::PNG));

        $this->assertTrue($this->check(new IsUploadedFile(), $this->png()));
        $this->assertFalse($this->check(new IsUploadedFile(), 'a.png'));
        $this->assertFalse($this->check(new IsUploadedFile(), $this->upload('', 'a', '', \UPLOAD_ERR_PARTIAL)));
        $this->assertTrue($this->check(new IsUploadedFile(maxSize: $size, minSize: $size), $this->png()));
        $this->assertFalse($this->check(new IsUploadedFile(maxSize: $size - 1), $this->png()));
        $this->assertFalse($this->check(new IsUploadedFile(minSize: $size + 1), $this->png()));
        $this->assertTrue($this->check(new IsUploadedFile(allowedTypes: ['image/png']), $this->png()));
        $this->assertFalse($this->check(new IsUploadedFile(allowedTypes: ['image/png']), $this->fakePng()));
    }

    public function test_isSize_limits_the_size_of_an_upload(): void
    {
        $file = $this->upload(\str_repeat('a', 2048), 'a.txt', 'text/plain');

        $this->assertTrue($this->check(new IsSize(2048), $file));
        $this->assertFalse($this->check(new IsSize(2047), $file));
        $this->assertTrue($this->check(new IsSize('2048B'), $file));
        $this->assertFalse($this->check(new IsSize('1KB'), $file));
        foreach (['2K', '1MB', '1G', '1TB', '1P'] as $size) {
            $this->assertTrue($this->check(new IsSize($size), $file), $size);
        }

        $this->expectException(\InvalidArgumentException::class);
        new IsSize('big');
    }

    public function test_isVideo(): void
    {
        $this->assertTrue($this->check(new IsVideo(), $this->mp4()));
        $this->assertTrue($this->check(new IsVideo(['video/mp4']), $this->mp4()));
        $this->assertFalse($this->check(new IsVideo(['webm']), $this->mp4()));
        $this->assertFalse($this->check(new IsVideo(), $this->mp4('a.php')));
        $this->assertTrue($this->check(new IsVideo(strict: false), $this->mp4('a.php')));
        $this->assertFalse($this->check(new IsVideo(), $this->mp4(error: \UPLOAD_ERR_PARTIAL)));
        $this->assertFalse($this->check(new IsVideo(), $this->upload('text', 'a.mp4', 'video/mp4')));
        $this->assertFalse($this->check(new IsVideo(), null));
        $this->assertStringContainsString('mp4', (new IsVideo(['mp4']))->message(null, 'clip'));

        $this->expectException(\InvalidArgumentException::class);
        new IsVideo(['png']);
    }

    public function test_mimeTypeGuesser(): void
    {
        $this->assertSame('json', MimeTypeGuesser::getExtension('application/json'));
        $this->assertNull(MimeTypeGuesser::getExtension('unknown/type'));
        $this->assertSame('application/json', MimeTypeGuesser::getMimeType('json'));
        $this->assertNull(MimeTypeGuesser::getMimeType('unknown'));
    }

    public function test_failed_upload_is_rejected_by_every_file_rule(): void
    {
        $rules = [
            new IsFile(), new IsImage(), new IsVideo(), new IsMimeType(['text/plain']), new IsUploadedFile(),
            new IsRequired(), new IsSize('1MB'), new Min(0), new Max(100),
        ];

        foreach ($rules as $rule) {
            $this->assertFalse($this->check($rule, new UploadedFile('', 'a.txt', '', \UPLOAD_ERR_PARTIAL)), $rule::class);
        }
    }

    public function test_size_units(): void
    {
        $rule = new class(1) extends IsSize {
            public function kilobytes(string|int|float $size): float
            {
                return $this->getKilobytesSize($size);
            }
        };
        $sizes = [
            '512' => 0.5, '512B' => 0.5, '3K' => 3.0, '3kb' => 3.0, '1.5MB' => 1536.0, '.5M' => 512.0,
            '1G' => 1024.0 ** 2, '1TB' => 1024.0 ** 3, '1P' => 1024.0 ** 4,
        ];

        foreach ($sizes as $size => $kilobytes) {
            $this->assertSame($kilobytes, $rule->kilobytes($size), (string) $size);
        }
        $this->assertSame(1.5 / 1024, $rule->kilobytes(1.5));

        foreach (['', '5XB', 'MB', "1MB\n"] as $size) {
            try {
                $rule->kilobytes($size);
                $this->fail("Expected InvalidArgumentException for '$size'");
            } catch (\InvalidArgumentException $e) {
                $this->assertSame('Size is not valid format', $e->getMessage());
            }
        }
    }

    public function test_file_helpers_available_to_custom_rules(): void
    {
        $file = ['name' => 'a', 'type' => '', 'tmp_name' => '', 'size' => 0, 'error' => 0];
        $rule = new IsSize(1);

        $this->assertTrue($rule->isUploadedFileValue($file));
        $this->assertFalse($rule->isUploadedFileValue(['name' => 'a']));
        $this->assertFalse($rule->isUploadedFileValue('a'));
        $this->assertNull($rule->resolveUploadedFileValue($file));
        $this->assertSame('a', (string) new Field('a'));
    }

    public function test_files_on_disk_are_supported(): void
    {
        $this->assertTrue($this->check(new IsImage(), new File($this->path(\base64_decode(self::PNG)))));
        $this->assertTrue($this->check(new IsExtension(['txt']), new File('/tmp/a.txt', false)));
    }

    public function test_marker_rules_accept_everything(): void
    {
        $this->assertTrue($this->check(new IsOptional(), null));
        $this->assertTrue($this->check(new Bail(), null));
    }

    public function test_min_and_max_use_the_bytes_of_an_upload(): void
    {
        $file = $this->upload(\str_repeat('a', 100), 'a.txt', 'text/plain');

        $this->assertTrue($this->check(new Min(100), $file));
        $this->assertFalse($this->check(new Min(101), $file));
        $this->assertTrue($this->check(new Max(100), $file));
        $this->assertFalse($this->check(new Max(99), $file));
    }

    public function test_messages_render_every_kind_of_value(): void
    {
        $this->assertSame('The f is not allowed H,One,1,true,null', (new IsIn([RuleSuit::Hearts, RulePure::One, 1, true, null]))->message('x', 'f'));
        $this->assertSame('The f is not allowing H', (new IsNotIn([RuleSuit::Hearts]))->message('x', 'f'));
        $this->assertSame('The f must be a date before end.', (new IsBefore('end'))->message('x', 'f'));
        $this->assertSame('x is bad', (new IsString(':value is bad'))->message('x', 'f'));
        $this->assertSame(':value is bad', (new IsString(':value is bad'))->message(['x'], 'f'));
    }

    /**
     * Whatever a client sends, a rule answers true or false: an exception or a warning would be a 500 error.
     */
    public function test_rules_never_fail_on_unexpected_input(): void
    {
        $rules = [
            new Equals('other'), new IsAccepted(), new IsAlpha(), new IsAlphaDash(), new IsAlphaNum(), new IsAlphaSpaces(),
            new IsBase64(), new IsBefore('other'), new IsBefore('now', format: 'd/m/Y'), new IsBeforeOrEqual('other'),
            new IsBoolean(), new IsCSSColor(), new IsDate(), new IsDate(transform: true), new IsDateString(),
            new IsDistinct(), new IsDistinct(strict: true), new IsDistinct(ignoreCase: true), new IsEmail(),
            new IsEmail(precise: true), new IsEnum(RuleSuit::class), new IsEnum(RuleLevel::class), new IsExtension(['txt']),
            new IsFile(), new IsFloat(transform: true), new IsGreaterThan('other'), new IsGreaterThanOrEqual('other'),
            new IsHexadecimal(), new IsIP(), new IsIPv4(), new IsIPv6(), new IsImage(), new IsIn(['a', 0, 1, true, null]),
            new IsInteger(transform: true), new IsJson(transform: true), new IsLatLong(), new IsLatitude(), new IsLongitude(),
            new IsList(), new IsLowercase(), new IsMacAddress(), new IsMap(), new IsMimeType(['text/plain']), new IsNotEmpty(),
            new IsNotIn(['a', 0, 1, true, null]), new IsNotRegex('/a/u'), new IsNumeric(),
            new IsPassword(['min' => ['min' => 1], 'max' => ['max' => 9], 'letters' => [], 'numbers' => [], 'symbols' => [], 'mixedCase' => []]),
            new IsPhone('VN'), new IsPositive(), new IsRegex('/a/u'), new IsRequired(), new IsRequiredWhen('other', ['a', 1]),
            new IsSize(3), new IsSize('1MB'), new IsStartsWith('a'), new IsString(), new IsUploadedFile(10, 0, ['text/plain']),
            new IsUppercase(), new IsUrl(), new IsUUID(IsUUID::V4), new IsVideo(), new Max(3), new Min(3),
        ];
        $inputs = [
            null, true, false, 0, -1, 1.5, \PHP_INT_MAX, '', ' ', 'a', '12', "12\n", "\xff\xfe", "a\0b", '99999999999999999999',
            [], [1, 2], ['a' => 1], [[1], null, new \stdClass()], new \stdClass(), new \DateTime(), RuleSuit::Hearts,
            $this->upload('', 'a.txt', 'text/plain'), new UploadedFile('', 'a.txt', '', \UPLOAD_ERR_PARTIAL),
        ];

        \set_error_handler(static fn(int $level, string $message) => throw new \ErrorException($message));
        try {
            foreach ($rules as $rule) {
                foreach ($inputs as $index => $input) {
                    foreach ([null, 'a', 1, [1], new \stdClass()] as $other) {
                        try {
                            $this->check(clone $rule, $input, ['other' => $other]);
                            $this->assertNotSame('', (clone $rule)->message($input, 'field'));
                        } catch (\Error | \Exception $e) {
                            $this->fail($rule::class . " on input #$index: " . $e->getMessage());
                        }
                    }
                }
            }
        } finally {
            \restore_error_handler();
        }
    }

    // ── IsPassword ─────────────────────────────────────────────────────────────

    public static function passwordCases(): iterable
    {
        yield 'min'       => [['min' => ['min' => 4]], 'abcd', 'abc'];
        yield 'max'       => [['max' => ['max' => 4]], 'abcd', 'abcde'];
        yield 'letters'   => [['letters' => []], '12a', '123'];
        yield 'numbers'   => [['numbers' => []], 'ab1', 'abc'];
        yield 'symbols'   => [['symbols' => []], 'ab!', 'abc'];
        yield 'mixedCase' => [['mixedCase' => []], 'aB', 'ab'];
    }

    #[DataProvider('passwordCases')]
    public function test_isPassword(array $rules, string $valid, string $invalid): void
    {
        $rule = new IsPassword($rules);

        $this->assertTrue($this->check($rule, $valid));
        $this->assertFalse($this->check($rule, $invalid));
        $this->assertFalse($this->check($rule, null));
        $this->assertFalse($this->check($rule, [$valid]));
    }

    public function test_isPassword_message_is_rendered_on_every_failure(): void
    {
        $rule = new IsPassword([
            'min'     => ['min' => 4, 'message' => 'The :attribute is short'],
            'numbers' => ['message' => 'The :attribute needs a number'],
        ]);

        foreach (['abc' => 'The pw is short', 'abcd' => 'The pw needs a number', 'xyz' => 'The pw is short'] as $value => $message) {
            $this->assertFalse($this->check($rule, $value));
            $this->assertSame($message, $rule->message($value, 'pw'));
        }
    }

    public function test_isPassword_has_a_default_message(): void
    {
        $rule = new IsPassword(['min' => ['min' => 4]]);

        $this->assertFalse($this->check($rule, 'abc'));
        $this->assertSame('The password pw is invalid.', $rule->message('abc', 'pw'));
    }

    public function test_isPassword_uncompromised(): void
    {
        // No request is sent: the answer of the API is replaced.
        $rule = fn(array $options) => new class(['uncompromised' => $options]) extends IsPassword {
            protected function searchPassword($hashPrefix): Collection
            {
                return new Collection([\substr(\strtoupper(\sha1('leaked')), 5) . ':3']);
            }
        };

        $this->assertFalse($this->check($rule([]), 'leaked'));
        $this->assertFalse($this->check($rule([]), ''));
        $this->assertTrue($this->check($rule(['threshold' => 3]), 'leaked'));
        $this->assertTrue($this->check($rule([]), 'not leaked'));
    }

    public function test_isPassword_reads_the_answer_of_the_api(): void
    {
        $hash = \strtoupper(\sha1('leaked'));
        $client = new class {
            public ?string $url = null;
            public string $body = '';
            public bool $success = true;
            public ?\Exception $exception = null;

            public function withHeaders(array $headers): static
            {
                return $this;
            }

            public function get(string $url): static
            {
                $this->url = $url;
                if ($this->exception !== null) {
                    throw $this->exception;
                }

                return $this;
            }

            public function successful(): bool
            {
                return $this->success;
            }

            public function body(): string
            {
                return $this->body;
            }
        };
        $client->body = "0000000000000000000000000000000000A:1\r\n" . \substr($hash, 5) . ":7\r\nno separator";

        $instance = new \ReflectionProperty(App::class, 'instance');
        $previous = $instance->getValue();
        $instance->setValue(null, null);
        try {
            App::getInstance()->singleton('http.client', static fn() => $client);

            $this->assertFalse($this->check(new IsPassword(['uncompromised' => []]), 'leaked'));
            $this->assertSame('https://api.pwnedpasswords.com/range/' . \substr($hash, 0, 5), $client->url);
            $this->assertTrue($this->check(new IsPassword(['uncompromised' => ['threshold' => 7]]), 'leaked'));
            $this->assertTrue($this->check(new IsPassword(['uncompromised' => []]), 'not leaked'));

            $client->success = false;
            $this->assertTrue($this->check(new IsPassword(['uncompromised' => []]), 'leaked'), 'an API failure does not block users');

            $log = new class {
                public array $errors = [];

                public function get(): static
                {
                    return $this;
                }

                public function error(mixed $error): void
                {
                    $this->errors[] = $error;
                }
            };
            App::getInstance()->singleton('log', static fn() => $log);
            $client->exception = new \RuntimeException('timeout');
            $this->assertTrue($this->check(new IsPassword(['uncompromised' => []]), 'leaked'));
            $this->assertSame([$client->exception], $log->errors);
        } finally {
            $instance->setValue(null, $previous);
        }
    }
}
