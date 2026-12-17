<?php

namespace Tests\Unit;

use Legaci\Validation\ValidationException;
use Legaci\Validation\Validator;
use PHPUnit\Framework\TestCase;
use Tests\Fixtures\Orders\OrderInput;
use Tests\Fixtures\Orders\Plan;
use Tests\Fixtures\Orders\Priority;
use Tests\Fixtures\Orders\ReviewInput;

class ValidatorTest extends TestCase
{
    protected function errorsFor(array $data): array
    {
        try {
            (new Validator())->make(OrderInput::class, $data);
        } catch (ValidationException $e) {
            return $e->errors;
        }

        $this->fail('Expected the input to be invalid.');
    }

    public function test_it_builds_nested_inputs_and_converts_string_values(): void
    {
        $order = (new Validator())->make(OrderInput::class, [
            'name' => 'Ada Lovelace',
            'email' => 'ada@example.com',
            'address' => ['postcode' => 'SW1A 1AA'],
            'items' => [['sku' => 'BOOK', 'quantity' => '3'], ['sku' => 'PEN', 'quantity' => 99]],
            'plan' => 'pro',
            'gift' => 'false',
            'deliverOn' => '2026-12-24',
            'flags' => ['2', 1],
            'unknown' => 'ignored',
        ]);

        $this->assertSame(3, $order->items[0]->quantity);
        $this->assertSame('PEN', $order->items[1]->sku);
        $this->assertSame('GB', $order->address->country);
        $this->assertSame(Plan::Pro, $order->plan);
        $this->assertFalse($order->gift);
        $this->assertNull($order->note);
        $this->assertSame('2026-12-24', $order->deliverOn->format('Y-m-d'));
        $this->assertSame([Priority::High, Priority::Low], $order->flags);
    }

    public function test_it_reports_every_error_with_its_field_path(): void
    {
        $errors = $this->errorsFor([
            'name' => 'A',
            'email' => 'not-an-email',
            'address' => ['postcode' => 'bad!'],
            'items' => [['sku' => 'BOOK', 'quantity' => 0], ['quantity' => 'x']],
            'plan' => 'gold',
            'gift' => 'yes',
            'deliverOn' => '2026-02-30',
            'flags' => [3],
        ]);

        $this->assertSame([
            'name' => ['Must be at least 2 characters.'],
            'email' => ['Must be a valid email address.'],
            'address.postcode' => ['Has an invalid format.'],
            'items.0.quantity' => ['Must be at least 1.'],
            'items.1.sku' => ['This field is required.'],
            'items.1.quantity' => ['Must be an integer.'],
            'plan' => ['Must be one of: free, pro.'],
            'gift' => ['Must be true or false.'],
            'deliverOn' => ['Must be an ISO 8601 date, such as 2026-12-17 or 2026-12-17T09:30:00Z.'],
            'flags.0' => ['Must be one of: 1, 2.'],
        ], $errors);
    }

    public function test_types_are_strict_for_json_values_and_required_fields_are_named(): void
    {
        $errors = $this->errorsFor([
            'name' => 12345,
            'email' => null,
            'address' => 'SW1A 1AA',
            'items' => ['first' => ['sku' => 'BOOK', 'quantity' => 1]],
            'note' => null,
        ]);

        $this->assertSame([
            'name' => ['Must be a string.'],
            'email' => ['This field is required.'],
            'address' => ['Must be an object.'],
            'items' => ['Must be a list.'],
        ], $errors);
    }

    public function test_rules_on_a_list_run_after_its_items_are_valid(): void
    {
        $errors = $this->errorsFor([
            'name' => 'Ada',
            'email' => 'ada@example.com',
            'address' => ['postcode' => 'SW1A 1AA'],
            'items' => [],
        ]);

        $this->assertSame(['items' => ['Must be at least 1 items.']], $errors);
    }

    public function test_trim_required_and_custom_messages(): void
    {
        $validator = new Validator();
        $errors = function (array $data) use ($validator): array {
            try {
                $validator->make(ReviewInput::class, $data);
            } catch (ValidationException $e) {
                return $e->errors;
            }

            return [];
        };

        // Trimmed before the length rule: 3 characters with spaces, 1 without.
        $this->assertSame(['body' => ['Between 2 and 10 characters, please.']], $errors(['body' => ' A ', 'rating' => 4]));
        // Eleven characters plus padding: trimmed, still too long.
        $this->assertSame(['body' => ['Between 2 and 10 characters, please.']], $errors(['body' => '  abcdefghijk  ', 'rating' => 4]));
        // Blank counts as missing; #[Required] beats the default of $rating.
        $this->assertSame([
            'body' => ['Write something first.'],
            'rating' => ['Pick a rating.'],
            'email' => ['That email looks wrong.'],
        ], $errors(['body' => "  \t\n ", 'email' => 'nope']));
        // Trim applies only to strings, so a number gets the type error, reworded.
        $this->assertSame(['body' => ['Send it as text.'], 'rating' => ['Must be an integer.']], $errors(['body' => 123, 'rating' => 'x']));

        $review = $validator->make(ReviewInput::class, ['body' => '  Great  ', 'title' => '   ', 'rating' => '4']);
        $this->assertSame('Great', $review->body);
        $this->assertNull($review->title, 'A blank optional field is null, not an empty string.');
        $this->assertSame(4, $review->rating);
    }
}
