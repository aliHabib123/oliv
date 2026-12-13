<?php

namespace Tests\Support;

use App\Support\JsonSchema\JsonSchemaValidator as AppJsonSchemaValidator;

/**
 * The contract tests' validator; the implementation lives in the app so the Home
 * screen editor validates saves with exactly the same rules.
 */
class JsonSchemaValidator extends AppJsonSchemaValidator {}
