<?php

namespace oihana\arango\controllers\traits;

use Psr\Http\Message\ServerRequestInterface as Request;

use oihana\arango\enums\Arango;
use oihana\enums\Char;
use oihana\exceptions\http\Error400;

use function oihana\controllers\helpers\getQueryParamString;

/**
 * Prepares the point a list is ordered from, the nearest document first (see
 * {@see \oihana\arango\models\traits\aql\SortTrait::prepareSort()}).
 *
 * Driven by `?near={"key":"geo","latitude":48.85,"longitude":2.35}` (JSON). The `key`
 * must be declared in `AQL::SORTABLE` ; the model ignores the point otherwise. It refuses a
 * point without a `key` or a coordinate.
 *
 * @package oihana\arango\controllers\traits
 * @since   1.12.0
 * @author  Marc Alcaraz
 */
trait PrepareNearTrait
{
    /**
     * Resolves the point of a list query.
     *
     * An absent or empty parameter, the JSON `null` or an empty object mean « no point » :
     * the predefined one is then returned.
     *
     * @param Request|null $request The HTTP request.
     * @param array        $args    Predefined options (`$args[Arango::NEAR]` as base).
     * @param array|null   $params  Echoed query params, populated by reference.
     *
     * @return array|null The point, or null when none is given.
     *
     * @throws Error400 If the `near` parameter is not valid JSON, or is not a JSON object.
     */
    protected function prepareNear( ?Request $request , array $args = [] , ?array &$params = null ) :?array
    {
        if ( isset( $request ) )
        {
            $value = getQueryParamString( $request , Arango::NEAR ) ;
            if ( is_string( $value ) && $value !== Char::EMPTY )
            {
                if ( !json_validate( $value ) )
                {
                    throw new Error400( 'The near parameter is not valid JSON.' ) ;
                }

                $near = json_decode( $value , true ) ;

                if ( $near !== null && $near !== [] )
                {
                    if ( !is_array( $near ) || array_is_list( $near ) )
                    {
                        throw new Error400
                        (
                            sprintf( 'The near parameter must be a JSON object, %s given.' , is_array( $near ) ? 'list' : get_debug_type( $near ) )
                        ) ;
                    }

                    $params[ Arango::NEAR ] = $value ;
                    return $near ;
                }
            }
        }

        $near = $args[ Arango::NEAR ] ?? null ;

        return is_array( $near ) && $near !== [] ? $near : null ;
    }
}
