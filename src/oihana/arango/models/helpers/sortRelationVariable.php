<?php

namespace oihana\arango\models\helpers;

use oihana\arango\db\enums\AQL;
use oihana\arango\enums\Scope;
use oihana\enums\Order;
use oihana\exceptions\ValidationException;
use org\schema\constants\Schema;

use function oihana\arango\db\helpers\assertAttributeName;
use function oihana\arango\db\operations\aqlAsc;
use function oihana\arango\db\operations\aqlDesc;
use function oihana\arango\db\operations\aqlSort;

/**
 * Generates the internal AQL 'SORT' clause for a relation sub-query (edge or join).
 *
 * This helper interprets a flexible sort definition and constructs the appropriate
 * AQL 'SORT' expression, shared by {@see sortEdgeVariable()} and {@see sortJoinVariable()}.
 *
 * `AQL::SORT` (or the definition itself, when it is a string) names the properties to sort on :
 *
 * - **a string** : one property, on `$sortRef` (the *vertex* for an edge, the *join document* for a join) ;
 * - **a list** : several properties, in that order, all on `$sortRef` ;
 * - **a table `property => scope`** : each property on the reference its {@see Scope} names —
 *   `Scope::VERTEX` on `$sortRef`, `Scope::EDGE` on `$edgeRef` ;
 * - **a mix** : an entry with an integer key is a property on `$sortRef`, an entry with a string
 *   key is a property and its scope.
 *
 * One `AQL::ORDER` (ASC by default) applies to every property. Without `AQL::SORT`, the relation
 * is sorted by `$defaultProperty` on `$defaultRef` in DESC order (the *edge* for an edge relation,
 * the same join document for a join).
 *
 * A definition that cannot be read is refused rather than sorted on something else : an empty
 * list, a property that is not a safe attribute name, a scope that is not one of {@see Scope}, or
 * `Scope::EDGE` where there is no edge (`$edgeRef` null, a join).
 *
 * @param array<mixed>|string|null $definition      The sort configuration (a `$definition` array, a legacy string, or null).
 * @param string                   $sortRef         The AQL variable reference carrying a property sorted on the vertex.
 * @param string                   $defaultRef      The AQL variable reference carrying the fallback default property.
 * @param string                   $defaultProperty The fallback property to sort by (default: 'created').
 * @param string|null              $edgeRef         The AQL variable reference of the edge, null when the relation has none.
 *
 * @return string The generated AQL 'SORT' clause.
 *
 * @throws ValidationException If the sort definition cannot be read.
 *
 * @example
 * ```php
 * // Explicit sort on the sortRef (ASC by default)
 * echo sortRelationVariable( 'name' , 'v' , 'e' );          // SORT v.name ASC
 *
 * // Explicit sort with order
 * echo sortRelationVariable( [ AQL::SORT => 'age' , AQL::ORDER => Order::DESC ] , 'v' , 'e' ); // SORT v.age DESC
 *
 * // Several properties, on the edge then on the vertex
 * echo sortRelationVariable( [ AQL::SORT => [ 'rank' => Scope::EDGE , 'name' ] ] , 'v' , 'e' , 'created' , 'e' );
 * // SORT e.rank ASC, v.name ASC
 *
 * // Fallback on the defaultRef in DESC
 * echo sortRelationVariable( null , 'v' , 'e' );            // SORT e.created DESC
 * ```
 */
function sortRelationVariable
(
    null|array|string $definition ,
    string            $sortRef ,
    string            $defaultRef ,
    string            $defaultProperty = Schema::CREATED ,
    ?string           $edgeRef         = null
)
: string
{
    $order = Order::ASC ;

    if ( is_array( $definition ) )
    {
        $order      = ( $definition[ AQL::ORDER ] ?? null ) === Order::DESC ? Order::DESC : Order::ASC ;
        $definition = $definition[ AQL::SORT ] ?? null ;
    }

    if ( $definition === null )
    {
        return aqlSort( aqlDesc( $defaultProperty , $defaultRef ) ) ;
    }

    if ( is_string( $definition ) )
    {
        $definition = [ $definition ] ;
    }

    if ( !is_array( $definition ) || $definition === [] )
    {
        throw new ValidationException( 'The sort of a relation must name at least one property.' ) ;
    }

    $expressions = [] ;

    foreach ( $definition as $key => $value )
    {
        $property = is_int( $key ) ? $value : $key ;
        $scope    = is_int( $key ) ? Scope::VERTEX : $value ;

        if ( !is_string( $property ) )
        {
            throw new ValidationException( sprintf( 'The sort property of a relation must be a string, %s given.' , get_debug_type( $property ) ) ) ;
        }

        assertAttributeName( $property ) ;

        $reference = match ( $scope )
        {
            Scope::VERTEX => $sortRef ,
            Scope::EDGE   => $edgeRef ?? throw new ValidationException( sprintf( 'The sort property "%s" is on the edge, but this relation has no edge.' , $property ) ) ,
            default       => throw new ValidationException( sprintf( 'The sort property "%s" has an unknown scope : "%s".' , $property , is_string( $scope ) ? $scope : get_debug_type( $scope ) ) ) ,
        };

        $expressions[] = $order === Order::DESC ? aqlDesc( $property , $reference ) : aqlAsc( $property , $reference ) ;
    }

    return aqlSort( $expressions ) ;
}
