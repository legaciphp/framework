<?php

namespace Tests\Unit;

use DateTimeImmutable;
use InvalidArgumentException;
use Legaci\Http\Field;
use Legaci\Http\FieldNames;
use Legaci\Http\Input;
use Legaci\Http\Json;
use Legaci\Validation\ValidationException;
use Legaci\Validation\Validator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Fixtures\Orders\AddressInput;
use Tests\Fixtures\Orders\OrderInput;
use Tests\Fixtures\Orders\OrderOutput;
use Tests\Fixtures\Orders\Plan;

class FieldNamesTest extends TestCase
{
    public static function names(): array
    {
        return [
            ['deliverOn', 'deliver_on'],
            ['userID', 'user_id'],
            ['HTMLParser', 'html_parser'],
            ['addressLine2', 'address_line2'],
            ['line2Text', 'line2_text'],
            ['already_snake', 'already_snake'],
            ['id', 'id'],
        ];
    }

    #[DataProvider('names')]
    public function test_snake_case_conversion(string $property, string $expected): void
    {
        $this->assertSame($expected, FieldNames::snake($property));
    }

    public function test_snake_case_input_reads_and_reports_json_names(): void
    {
        $input = new class('', 0) implements Input {
            public function __construct(#[Field('zip')] public string $postcode, public int $lineCount)
            {
            }
        };

        $validator = new Validator(new FieldNames('snake'));

        $this->assertSame(3, $validator->make($input::class, ['zip' => 'N1', 'line_count' => '3'])->lineCount);

        try {
            $validator->make($input::class, ['postcode' => 'N1', 'lineCount' => 'x']);
            $this->fail('Expected the input to be invalid.');
        } catch (ValidationException $e) {
            $this->assertSame(['zip' => ['This field is required.'], 'line_count' => ['This field is required.']], $e->errors);
        }
    }

    public function test_nested_error_paths_use_json_names(): void
    {
        try {
            (new Validator(new FieldNames('snake')))->make(OrderInput::class, [
                'name' => 'Ada',
                'email' => 'ada@example.com',
                'address' => ['postcode' => 'SW1A 1AA'],
                'items' => [['sku' => 'BOOK', 'quantity' => 1]],
                'deliver_on' => 'soon',
            ]);
            $this->fail('Expected the input to be invalid.');
        } catch (ValidationException $e) {
            $this->assertSame(['deliver_on'], array_keys($e->errors));
        }
    }

    public function test_snake_case_output_renames_properties_but_not_data(): void
    {
        $output = new OrderOutput(7, Plan::Pro, new DateTimeImmutable('2026-12-17T09:30:00+00:00'), new AddressInput('SW1A 1AA'), tags: ['camelKey' => 1]);
        $output->meta->dynamicKey = true;

        $this->assertSame([
            'id' => 7,
            'plan' => 'pro',
            'placed_at' => '2026-12-17T09:30:00+00:00',
            'address' => ['postcode' => 'SW1A 1AA', 'country' => 'GB'],
            'tags' => ['camelKey' => 1],
            'meta' => ['dynamicKey' => true],
        ], (new Json(new FieldNames('snake')))->normalize($output));
    }

    public function test_unknown_cases_are_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new FieldNames('kebab');
    }
}
