<?php

namespace oihana\arango\models\traits\aql\filters;

use oihana\arango\db\enums\AQL;
use oihana\arango\exceptions\RequestValidationException;
use oihana\arango\models\enums\filters\FilterComparator;
use oihana\arango\models\enums\filters\FilterParam;
use oihana\arango\models\traits\aql\BindTrait;
use oihana\enums\Char;
use oihana\exceptions\BindException;

use org\schema\constants\Schema;

use function oihana\arango\db\functions\geo\distance;
use function oihana\arango\db\helpers\buildBetweenClauses;
use function oihana\arango\db\helpers\resolveGeoPoint;
use function oihana\core\strings\key;

/**
 * This trait defines the geospatial filter helpers.
 *
 * ### Configure
 * Declare a {@see FilterType::GEO} key in the model (`Documents`) definition.
 * The value stored under that key is expected to be a Schema.org
 * `GeoCoordinates`-shaped object, i.e. `<key>.latitude` and `<key>.longitude`.
 * ```
 * AQL::FILTERS =>
 * [
 *     'geo' => FilterType::GEO ,
 * ]
 * ```
 *
 * ### Use
 * The `distance` operator filters documents by their distance (in meters) to a reference point.
 * The radius bounds reuse the `min` / `max` keys, exactly like `between`:
 * ```
 * // within 5 km
 * ?filter={ "key":"geo", "op":"distance", "val":{ "latitude":48.85, "longitude":2.35 }, "max":5000 }
 * // → (DISTANCE(doc.geo.latitude, doc.geo.longitude, @lat, @lng) >= 0 && DISTANCE(…) <= @max)
 *
 * // ring between 1 km and 5 km
 * ?filter={ "key":"geo", "op":"distance", "val":{ "latitude":48.85, "longitude":2.35 }, "min":1000, "max":5000 }
 * ```
 *
 * `DISTANCE` reads two scalar attributes, so the predicate is index-accelerated
 * when a two-field `GeoIndex` is declared over `<key>.latitude` /
 * `<key>.longitude` (`geoJson: false`).
 */
trait HasFilterGeo
{
    use BindTrait ;

    /**
     * Prepares the filter clause for a geospatial attribute.
     *
     * A document without coordinates never answers. Its distance is `null`, and AQL ranks `null` below every number : it
     * would be « within 5 km » of everything. The lower bound settles it — `0` when the request gives none, which every
     * real distance reaches — and the geo index still reads the clause.
     *
     * @param array $init
     * @param array|null $binds
     * @param string $doc
     *
     * @return string|null The AQL condition.
     *
     * @throws BindException
     * @throws RequestValidationException When the request names another operator, a value that is not a complete point,
     *                                    no radius, or a radius that is not a number.
     */
    protected function prepareFilterGeo( array $init = [] , ?array &$binds = null , string $doc = AQL::DOC ): ?string
    {
        // The key is guaranteed by the dispatch (a declared FilterType::GEO attribute).
        $key = (string) ( $init[ FilterParam::KEY ] ?? Char::EMPTY ) ;

        $operator = $init[ FilterParam::OP ] ?? FilterComparator::DISTANCE ;

        if ( $operator !== FilterComparator::DISTANCE )
        {
            throw $this->unreadableGeoFilter( $key , 'takes the "distance" operator only' ) ;
        }

        [ $latitude , $longitude ] = resolveGeoPoint( $init[ FilterParam::VAL ] ?? null ) ;

        if ( !$this->isGeoNumber( $latitude ) || !$this->isGeoNumber( $longitude ) )
        {
            throw $this->unreadableGeoFilter( $key , 'takes a point : {"latitude":…,"longitude":…}, two numbers' ) ;
        }

        // A radius is a VALUE, not a key — `{"min":0,"max":null}` still gives one.
        $min = $init[ FilterParam::MIN ] ?? null ;
        $max = $init[ FilterParam::MAX ] ?? null ;

        if ( $min === null && $max === null )
        {
            throw $this->unreadableGeoFilter( $key , 'needs a radius in meters : "min", "max" or both' ) ;
        }

        if ( ( $min !== null && !$this->isGeoNumber( $min ) ) || ( $max !== null && !$this->isGeoNumber( $max ) ) )
        {
            throw $this->unreadableGeoFilter( $key , 'takes a radius in meters : "min" and "max" are numbers' ) ;
        }

        $expression = distance
        (
            key( $key . Char::DOT . Schema::LATITUDE  , $doc ) ,
            key( $key . Char::DOT . Schema::LONGITUDE , $doc ) ,
            $this->bind( $latitude  , $binds ) ,
            $this->bind( $longitude , $binds )
        ) ;

        return buildBetweenClauses
        (
            $expression ,
            $this->bind( $min ?? 0 , $binds ) ,
            $max === null ? null : $this->bind( $max , $binds )
        ) ;
    }

    /**
     * Says whether a coordinate or a radius is a number — a text is not one, even `"48.85"`.
     *
     * @param mixed $value The coordinate or the radius, as the request sent it.
     *
     * @return bool
     */
    private function isGeoNumber( mixed $value ) :bool
    {
        return is_int( $value ) || is_float( $value ) ;
    }

    /**
     * Builds the refusal of a distance filter the request writes wrong.
     *
     * @param string $key    The key of the filter.
     * @param string $reason What the filter takes.
     *
     * @return RequestValidationException The `400` refusal, ready to be thrown.
     */
    private function unreadableGeoFilter( string $key , string $reason ) :RequestValidationException
    {
        return new RequestValidationException( sprintf( 'The filter "%s" %s.' , $key , $reason ) ) ;
    }
}
