<?php

/*
 * This file is part of the NzoElasticQueryBundle package.
 *
 * (c) Ala Eddine Khefifi <alakfpro@gmail.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace Nzo\ElasticQueryBundle\Validator;

use JsonSchema\Constraints\Constraint;
use JsonSchema\Validator;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

/**
 * @internal
 *
 * @phpstan-type SearchInput object{query: object{search: \stdClass, sort?: list<object{field: string, order: 'ASC'|'DESC'}>}}
 */
class SchemaValidator
{
    private const JSON_DEPTH = 32;

    private readonly \stdClass $querySchema;
    private readonly \stdClass $conditionSchema;

    public function __construct(private readonly int $maxQueryBytes)
    {
        $this->querySchema = $this->readSchema('schema.json');
        $this->conditionSchema = $this->readSchema('schema_properties.json');
    }

    /**
     * @param array<string, mixed>|string|\stdClass $query
     *
     * @return SearchInput
     */
    public function decode(string|array|\stdClass $query): object
    {
        $fromPhp = !\is_string($query);
        try {
            if ($fromPhp) {
                $budget = $this->maxQueryBytes;
                $this->checkPhpInput($query, $budget);
                $query = json_encode($query, \JSON_THROW_ON_ERROR, self::JSON_DEPTH);
            }

            if (\strlen($query) > $this->maxQueryBytes) {
                throw new BadRequestHttpException('The search query is too large.');
            }
            $decoded = json_decode($query, false, self::JSON_DEPTH, \JSON_THROW_ON_ERROR);
            if (!$fromPhp) {
                // JSON numbers may decode to non-finite PHP floats.
                $budget = $this->maxQueryBytes;
                $this->checkPhpInput($decoded, $budget);
            }
        } catch (\JsonException) {
            throw new BadRequestHttpException('Invalid JSON or search query nesting too deep.');
        }

        // An empty PHP array can represent the empty search object. A JSON array cannot.
        if ($fromPhp && $decoded instanceof \stdClass && ($decoded->query ?? null) instanceof \stdClass && [] === ($decoded->query->search ?? null)) {
            $decoded->query->search = new \stdClass();
        }

        $this->validateEnvelope($decoded);

        return $decoded;
    }

    /** @phpstan-assert object{field: string} $condition */
    public function validateCondition(\stdClass $condition): void
    {
        $this->validate($condition, $this->conditionSchema, 'Each condition must contain a field and one supported operator with a valid value.');
    }

    /** @phpstan-assert SearchInput $input */
    private function validateEnvelope(mixed $input): void
    {
        $this->validate($input, $this->querySchema, 'Invalid search envelope or sort list.');
    }

    private function checkPhpInput(mixed $input, int &$budget, int $depth = 0): void
    {
        if ($depth >= self::JSON_DEPTH) {
            throw new BadRequestHttpException('The search query nesting is too deep.');
        }

        $budget -= \is_string($input) ? \strlen($input) + 1 : 1;
        if ($budget < 0) {
            throw new BadRequestHttpException('The search query is too large.');
        }

        if (\is_array($input) || $input instanceof \stdClass) {
            foreach ($input instanceof \stdClass ? get_object_vars($input) : $input as $key => $value) {
                $budget -= \strlen((string) $key);
                $this->checkPhpInput($value, $budget, $depth + 1);
            }
        } elseif ((null !== $input && !\is_scalar($input)) || (\is_float($input) && !is_finite($input))) {
            throw new BadRequestHttpException('Only JSON-compatible values are supported in search queries.');
        }
    }

    private function validate(mixed $input, \stdClass $schema, string $message): void
    {
        $validator = new Validator();
        $validator->validate($input, clone $schema, Constraint::CHECK_MODE_NORMAL);
        if (!$validator->isValid()) {
            throw new BadRequestHttpException($message);
        }
    }

    private function readSchema(string $name): \stdClass
    {
        $json = file_get_contents(__DIR__ . '/../Json/Validation/' . $name);
        $schema = false === $json ? null : json_decode($json, false, self::JSON_DEPTH, \JSON_THROW_ON_ERROR);

        return $schema instanceof \stdClass ? $schema : throw new \LogicException('The search query schema is missing or invalid.');
    }
}
