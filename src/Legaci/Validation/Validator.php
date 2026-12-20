<?php

namespace Legaci\Validation;

use BackedEnum;
use DateTimeImmutable;
use DateTimeInterface;
use Exception;
use Legaci\Http\FieldNames;
use Legaci\Http\Input;
use Legaci\Validation\Rules\ListOf;
use Legaci\Validation\Rules\Required;
use Legaci\Validation\Rules\Rule;
use Legaci\Validation\Rules\Trim;
use Legaci\Validation\Rules\WrongType;
use LogicException;
use ReflectionAttribute;
use ReflectionClass;
use ReflectionEnum;
use ReflectionNamedType;
use ReflectionParameter;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * Builds Input classes from request data. Each constructor parameter is
 * read by name, converted to its declared type, and checked against its
 * rule attributes. Every error is collected before failing, keyed by field
 * path such as "address.postcode" or "items.1.quantity".
 *
 * A parameter is required unless it is nullable or has a default, or when it
 * has #[Required]; #[Trim] trims a string first, and blank counts as missing.
 * #[Required], #[WrongType], and each rule's message argument replace the
 * default errors.
 * Numbers
 * and booleans sent as strings, as in query strings and forms, are
 * converted; any other type mismatch is an error. Unknown fields are ignored.
 * Fields are read by their JSON names, as set by FieldNames.
 */
class Validator
{
    /**
     * Each Input class's fields, read by reflection once and reused: a
     * long-running worker validates the same classes on every request.
     *
     * @var array<class-string, list<array{parameter: ReflectionParameter, key: string, type: ?\ReflectionType, itemType: ?string, rules: list<Rule>, trim: bool, required: ?Required, wrongType: ?WrongType}>>
     */
    protected array $fields = [];

    public function __construct(protected FieldNames $names = new FieldNames())
    {
    }

    /**
     * @template T of object
     *
     * @param  class-string<T>  $class
     * @return T
     *
     * @throws ValidationException
     */
    public function make(string $class, array $data, string $path = ''): object
    {
        $arguments = [];
        $errors = [];

        foreach ($this->fields[$class] ??= $this->describe($class) as $definition) {
            $key = $definition['key'];
            $field = $path === '' ? $key : "$path.$key";

            try {
                $arguments[$definition['parameter']->getName()] = $this->resolve($definition, $data, $field);
            } catch (ValidationException $e) {
                $errors += $e->errors;
            }
        }

        if ($errors !== []) {
            throw new ValidationException($errors);
        }

        return new $class(...$arguments);
    }

    /**
     * @param  class-string  $class
     * @return list<array{parameter: ReflectionParameter, key: string, type: ?\ReflectionType, itemType: ?string, rules: list<Rule>, trim: bool, required: ?Required, wrongType: ?WrongType}>
     */
    protected function describe(string $class): array
    {
        return array_map(fn (ReflectionParameter $parameter) => [
            'parameter' => $parameter,
            'key' => $this->names->for($parameter),
            'type' => $parameter->getType(),
            'itemType' => ($parameter->getAttributes(ListOf::class)[0] ?? null)?->newInstance()->type,
            'rules' => array_map(
                fn (ReflectionAttribute $attribute) => $attribute->newInstance(),
                $parameter->getAttributes(Rule::class, ReflectionAttribute::IS_INSTANCEOF),
            ),
            'trim' => $parameter->getAttributes(Trim::class) !== [],
            'required' => ($parameter->getAttributes(Required::class)[0] ?? null)?->newInstance(),
            'wrongType' => ($parameter->getAttributes(WrongType::class)[0] ?? null)?->newInstance(),
        ], (new ReflectionClass($class))->getConstructor()?->getParameters() ?? []);
    }

    protected function resolve(array $definition, array $data, string $field): mixed
    {
        ['parameter' => $parameter, 'key' => $name, 'type' => $type] = $definition;
        $value = $data[$name] ?? null;
        $present = array_key_exists($name, $data);

        if ($definition['trim'] && is_string($value) && ($value = trim($value)) === '') {
            [$value, $present] = [null, false];
        }

        if ($value === null) {
            $required = $definition['required'];

            return match (true) {
                $required !== null => $this->fail($field, $required->message),
                $present && $type?->allowsNull() => null,
                $parameter->isDefaultValueAvailable() => $parameter->getDefaultValue(),
                $type === null || $type->allowsNull() => null,
                default => $this->fail($field, 'This field is required.'),
            };
        }

        if ($type !== null && ! $type instanceof ReflectionNamedType) {
            throw new LogicException("Input field [$field] must have a single type; union and intersection types are not supported.");
        }

        try {
            $value = $this->cast($type?->getName() ?? 'mixed', $value, $field, $definition['itemType']);
        } catch (ValidationException $e) {
            // Only the field's own type error; nested fields keep theirs.
            if ($definition['wrongType'] === null || ! isset($e->errors[$field])) {
                throw $e;
            }

            throw new ValidationException([$field => [$definition['wrongType']->message]] + $e->errors);
        }

        $messages = [];

        foreach ($definition['rules'] as $rule) {
            if (($message = $rule->validate($value)) !== null) {
                $messages[] = $message;
            }
        }

        return $messages === [] ? $value : throw new ValidationException([$field => $messages]);
    }

    protected function cast(string $type, mixed $value, string $field, ?string $itemType = null): mixed
    {
        return match (true) {
            $type === 'mixed' => $value,
            $type === 'string' => is_string($value) ? $value : $this->fail($field, 'Must be a string.'),
            $type === 'int' => is_int($value) || (is_string($value) && preg_match('/^-?\d+$/', $value))
                ? (int) $value
                : $this->fail($field, 'Must be an integer.'),
            $type === 'float' => is_int($value) || is_float($value) || (is_string($value) && is_numeric($value))
                ? (float) $value
                : $this->fail($field, 'Must be a number.'),
            $type === 'bool' => match (true) {
                is_bool($value) => $value,
                in_array($value, [1, '1', 'true'], true) => true,
                in_array($value, [0, '0', 'false'], true) => false,
                default => $this->fail($field, 'Must be true or false.'),
            },
            $type === 'array' => $this->castArray($value, $field, $itemType),
            is_subclass_of($type, BackedEnum::class) => $this->castEnum($type, $value, $field),
            is_subclass_of($type, Input::class) => is_array($value)
                ? $this->make($type, $value, $field)
                : $this->fail($field, 'Must be an object.'),
            $type === DateTimeImmutable::class, $type === DateTimeInterface::class => $this->castDate($value, $field),
            $type === UploadedFile::class => $this->castFile($value, $field),
            default => throw new LogicException("Input field [$field] has unsupported type [$type]."),
        };
    }

    protected function castArray(mixed $value, string $field, ?string $itemType): array
    {
        if (! is_array($value) || ($itemType !== null && ! array_is_list($value))) {
            $this->fail($field, $itemType === null ? 'Must be an array.' : 'Must be a list.');
        }

        if ($itemType === null) {
            return $value;
        }

        $items = [];
        $errors = [];

        foreach ($value as $index => $item) {
            try {
                $items[] = $item === null
                    ? $this->fail("$field.$index", 'This field is required.')
                    : $this->cast($itemType, $item, "$field.$index");
            } catch (ValidationException $e) {
                $errors += $e->errors;
            }
        }

        return $errors === [] ? $items : throw new ValidationException($errors);
    }

    /**
     * @param  class-string<BackedEnum>  $enum
     */
    protected function castEnum(string $enum, mixed $value, string $field): BackedEnum
    {
        $backing = (string) (new ReflectionEnum($enum))->getBackingType();

        try {
            $case = $enum::tryFrom($this->cast($backing, $value, $field));
        } catch (ValidationException) {
            $case = null;
        }

        return $case ?? $this->fail($field, 'Must be one of: '.implode(', ', array_column($enum::cases(), 'value')).'.');
    }

    /**
     * Accept ISO 8601 dates and date-times, such as "2026-12-17" or
     * "2026-12-17T09:30:00Z", and reject impossible dates like "2026-02-30".
     */
    protected function castDate(mixed $value, string $field): DateTimeImmutable
    {
        $iso = '/^\d{4}-\d{2}-\d{2}(T\d{2}:\d{2}(:\d{2}(\.\d+)?)?(Z|[+-]\d{2}:?\d{2})?)?$/';

        if (is_string($value) && preg_match($iso, $value)) {
            try {
                $date = new DateTimeImmutable($value);

                if ($date->format('Y-m-d') === substr($value, 0, 10)) {
                    return $date;
                }
            } catch (Exception) {
            }
        }

        $this->fail($field, 'Must be an ISO 8601 date, such as 2026-12-17 or 2026-12-17T09:30:00Z.');
    }

    /**
     * A file from a multipart form that arrived whole. A file that didn't
     * arrive at all reads as missing before this.
     */
    protected function castFile(mixed $value, string $field): UploadedFile
    {
        if (! $value instanceof UploadedFile) {
            $this->fail($field, 'Must be a file, sent as multipart/form-data.');
        }

        return $value->isValid() ? $value : $this->fail($field, match ($value->getError()) {
            UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'The file is larger than the server accepts.',
            UPLOAD_ERR_PARTIAL => 'The file only partly arrived; send it again.',
            UPLOAD_ERR_NO_FILE => 'This field is required.',
            default => 'The file could not be received.',
        });
    }

    protected function fail(string $field, string $message): never
    {
        throw new ValidationException([$field => [$message]]);
    }
}
