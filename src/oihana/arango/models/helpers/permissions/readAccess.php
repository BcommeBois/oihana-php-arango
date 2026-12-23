<?php

namespace oihana\arango\models\helpers\permissions;

use oihana\arango\enums\Field;
use oihana\arango\enums\Filter;
use oihana\arango\models\enums\ReadAccess;
use oihana\enums\Char;

use org\schema\constants\Prop;

use function oihana\arango\models\helpers\isAuthorized;

/**
 * Says what a set of projections gives of a **stored** path to the caller.
 *
 * A projection is found by the attribute it reads (`Field::NAME`, dotted or not), and by its own name : a lock put on
 * `wage`, read from `salary`, answers for both. The fields of a wrapper (`Filter::WRAP`) read the document that holds
 * the wrapper, and are looked up at its level.
 *
 * - A lock wins wherever it is : on the field, on one of its parents, or — when `$whole` asks for the value itself —
 *   on one of the fields it holds. What a relation holds is not looked at : the document stores its reference.
 * - The lock of a wrapper only covers what is served nowhere else : a name served in clear stays readable when a
 *   locked wrapper repeats it.
 *
 * @param array<int,string>                 $segments The stored path, segment by segment, without any list marker.
 * @param array<int,array<array-key,mixed>> $maps     The field maps to look into.
 * @param array<array-key,mixed>            $init     The request-level init. Reads `Arango::AUTHORIZER`.
 * @param bool                              $whole    Whether the value itself is asked for, and not its presence or its size.
 * @param bool                              $held     Whether the maps sit in a wrapper the caller may not read.
 *
 * @return string One of {@see ReadAccess}.
 *
 * @example
 * ```php
 * use function oihana\arango\models\helpers\permissions\readAccess;
 *
 * $fields = [ 'wage' => [ Field::NAME => 'salary' , Field::REQUIRES => 'hr:read' ] ] ;
 * $denied = [ Arango::AUTHORIZER => fn() => false ] ;
 *
 * readAccess( [ 'salary' ] , [ $fields ] , $denied ) ; // 'refused'
 * readAccess( [ 'name'   ] , [ $fields ] , $denied ) ; // 'none'
 * ```
 *
 * @package oihana\arango\models\helpers\permissions
 * @since   1.12.0
 * @author  Marc Alcaraz
 */
function readAccess( array $segments , array $maps , array $init = [] , bool $whole = false , bool $held = false ) :string
{
    $found = [] ;
    $depth = count( $segments ) ;
    $given = $held ? ReadAccess::HELD : ReadAccess::SERVED ;

    foreach ( $maps as $map )
    {
        foreach ( $map as $key => $definition )
        {
            // `[ 'name' ]` declares a field as `[ 'name' => [] ]` does.
            $name       = is_int( $key ) && is_string( $definition ) ? $definition : (string) $key ;
            $definition = is_array( $definition ) ? $definition : [] ;
            $filter     = $definition[ Field::FILTER ] ?? null ;

            if ( $filter === Filter::WRAP )
            {
                $found[] = readAccess( $segments , subFieldMaps( $definition ) , $init , $whole , $held || !isAuthorized( $definition , $init ) ) ;
            }

            $default = match( $filter )
            {
                Filter::ID       => Prop::_KEY ,
                Filter::REVISION => Prop::_REV ,
                default          => $name ,
            } ;

            $stored = $definition[ Field::NAME ] ?? $default ;
            $stored = is_string( $stored ) ? str_replace( Char::GRAVE_ACCENT , Char::EMPTY , $stored ) : $name ;

            foreach ( $stored === $name ? [ $name ] : [ $name , $stored ] as $source )
            {
                // Most fields read another attribute : they are left out before anything is cut.
                if ( $source !== $segments[ 0 ] && !str_starts_with( $source , $segments[ 0 ] . Char::DOT ) )
                {
                    continue ;
                }

                $source = explode( Char::DOT , $source ) ;
                $length = count( $source ) ;
                $common = min( $length , $depth ) ;

                if ( array_slice( $source , 0 , $common ) !== array_slice( $segments , 0 , $common ) || ( $length > $depth && !$whole ) )
                {
                    continue ;
                }

                if ( !isAuthorized( $definition , $init ) )
                {
                    return ReadAccess::REFUSED ;
                }

                $below = subFieldMaps( $definition ) ;

                if ( $length < $depth && $below !== [] )
                {
                    $found[] = readAccess( array_slice( $segments , $length ) , $below , $init , $whole , $held ) ;
                    continue ;
                }

                if ( $length >= $depth && $whole && !isRelationFilter( $filter ) && hasLockedField( $below , $init ) )
                {
                    return ReadAccess::REFUSED ;
                }

                // A part of the path does not serve it all, but a part held back is enough to hold it.
                if ( $length <= $depth || $held )
                {
                    $found[] = $given ;
                }
            }
        }
    }

    foreach ( [ ReadAccess::REFUSED , ReadAccess::SERVED , ReadAccess::HELD ] as $access )
    {
        if ( in_array( $access , $found , true ) )
        {
            return $access ;
        }
    }

    return ReadAccess::NONE ;
}
