<?php

namespace oihana\arango\models\helpers\declarations;

use ReflectionAttribute;
use ReflectionClass;
use ReflectionException;
use ReflectionProperty;

use oihana\arango\db\enums\Hydration;

use oihana\reflect\attributes\HydrateKey;
use oihana\reflect\attributes\Transient;

use org\schema\constants\Schema;
use org\schema\Thing;

/**
 * Lists the keys of a document that a class keeps when it is built from it. Any other key is dropped.
 *
 * A {@see Thing} is built by its constructor, which keeps the keys named after its public properties, `@type` and
 * `@context`. The reflection — any other class, or a model in {@see Hydration::REFLECTION} — also reads
 * `#[HydrateKey]`, which renames the key of a property, and leaves out the properties marked `#[Transient]`.
 *
 * @param string $class     The name of an existing class.
 * @param string $hydration How the model builds its documents, one of the {@see Hydration} modes.
 *
 * @return array<int, string> The keys.
 *
 * @throws ReflectionException If the class does not exist.
 *
 * @example
 * ```php
 * use function oihana\arango\models\helpers\declarations\hydratedKeys;
 *
 * $dropped = array_diff( [ 'name' , 'nickname' ] , hydratedKeys( Person::class ) ) ; // [ 1 => 'nickname' ]
 * ```
 *
 * @package oihana\arango\models\helpers\declarations
 * @since   1.12.0
 * @author  Marc Alcaraz
 */
function hydratedKeys( string $class , string $hydration = Hydration::CONSTRUCTOR ) :array
{
    $reflected = !is_a( $class , Thing::class , true ) || $hydration === Hydration::REFLECTION ;

    $keys = [ Schema::AT_CONTEXT , Schema::AT_TYPE ] ; // written by the class itself.

    foreach ( new ReflectionClass( $class )->getProperties( ReflectionProperty::IS_PUBLIC ) as $property )
    {
        if ( $property->isStatic() )
        {
            continue ;
        }

        if ( !$reflected )
        {
            $keys[] = $property->getName() ;
            continue ;
        }

        if ( $property->getAttributes( Transient::class , ReflectionAttribute::IS_INSTANCEOF ) !== [] )
        {
            continue ;
        }

        $renamed = $property->getAttributes( HydrateKey::class )[ 0 ] ?? null ;

        array_push( $keys , ...( $renamed?->newInstance()->keys ?? [ $property->getName() ] ) ) ;
    }

    return $keys ;
}
