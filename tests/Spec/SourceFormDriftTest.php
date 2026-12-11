<?php
namespace Tests\Spec;

use Opis\JsonSchema\Validator;
use OSC\Blueprint\BlueprintValidator;
use OSC\Source\HttpUrl;
use OSC\Source\SourceForm;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Tests\Source\SourceFormTest;

require_once dirname(__DIR__) . '/Source/SourceFormTest.php';

/**
 * SourceForm recognizes a value as the pinned schema's datasource.* definitions do: for every value of
 * the spec's form table, the one definition that accepts it (or none) is the form SourceForm gives.
 * Recognition only: whether a value can be used is the resolver's question.
 */
#[CoversClass(SourceForm::class)]
#[UsesClass(BlueprintValidator::class)]
#[UsesClass(HttpUrl::class)]
class SourceFormDriftTest extends TestCase
{
    private const DEFS = [
        'datasource.relativePath' => SourceForm::RelativePath,
        'datasource.url' => SourceForm::Url,
        'datasource.git' => SourceForm::Git,
    ];

    private static ?Validator $validator = null;

    /** @return array<string,array{0:string,1:?SourceForm}> */
    public static function specCases(): array
    {
        return SourceFormTest::specCases();
    }

    #[DataProvider('specCases')]
    public function testSourceFormAgreesWithTheSchema(string $value, ?SourceForm $expected): void
    {
        $accepting = [];
        foreach (self::DEFS as $def => $form) {
            $result = self::validator()->validate($value, BlueprintValidator::SCHEMA_ID . '#/$defs/' . $def);
            if ($result->isValid()) {
                $accepting[] = $form;
            }
        }

        $this->assertLessThanOrEqual(1, count($accepting), 'the schema gives a value at most one form');
        $this->assertSame($accepting[0] ?? null, SourceForm::of($value), 'SourceForm::of() and the schema disagree');
    }

    private static function validator(): Validator
    {
        if (self::$validator === null) {
            self::$validator = new Validator();
            self::$validator->resolver()->registerFile(BlueprintValidator::SCHEMA_ID, (new BlueprintValidator())->schemaFile());
        }
        return self::$validator;
    }
}
