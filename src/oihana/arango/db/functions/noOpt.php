<?php

namespace oihana\arango\db\functions;

use oihana\arango\db\enums\functions\MiscFunction;

use function oihana\core\strings\func;

/**
 * Hides an expression from the query optimizer.
 *
 * This helper wraps the ArangoDB AQL function `NOOPT()`.
 *
 * The value does not change. The optimizer no longer looks inside the expression, so it cannot answer it with an index that reads less
 * than what is written : on ArangoDB 3.12, an index on `addresses[*].city` answers `@v IN (doc.addresses[* FILTER …])[*].city` without
 * applying the inner `FILTER`.
 *
 * @example
 * ```php
 * use function oihana\arango\db\functions\noOpt;
 *
 * noOpt( 'doc.addresses[* FILTER CURRENT.public]' ) ; // NOOPT(doc.addresses[* FILTER CURRENT.public])
 * ```
 *
 * @param mixed $expression The expression to hide.
 *
 * @return string
 *
 * @see https://docs.arangodb.com/stable/aql/functions/miscellaneous/#noopt
 *
 * @package oihana\arango\db\functions
 * @since   1.12.0
 * @author  Marc Alcaraz
 */
function noOpt( mixed $expression ) :string
{
    return func( MiscFunction::NOOPT , [ $expression ] ) ;
}
