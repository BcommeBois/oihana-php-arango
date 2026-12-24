<?php

namespace oihana\arango\enums;

use oihana\reflect\traits\ConstantsTrait;

/**
 * The filter enumeration.
 */
class Filter
{
    use ConstantsTrait ;

    public const string ARRAY           = 'array' ;
    public const string ARRAY_COUNT     = 'array_count' ;
    public const string ARRAY_EXPANSION = 'array_expansion' ;
    public const string ARRAY_FIRST     = 'array_first' ;
    public const string BOOL            = 'bool' ;
    public const string DATETIME        = 'dateTime' ;
    public const null   DEFAULT         = null ;
    public const string DISTANCE        = 'distance' ;
    public const string DOCUMENT        = 'document' ;
    public const string EDGE            = 'edge' ;
    public const string EDGES_COUNT     = 'edgeCount' ;
    public const string EDGES           = 'edges' ;
    public const string ID              = 'id' ;
    public const string MAP             = 'map' ;
    public const string NUMBER          = 'number' ;
    public const string JOIN            = 'join' ;
    public const string JOINS           = 'joins' ;
    public const string JOIN_ARRAY      = 'join_array' ;
    public const string JOINS_COUNT     = 'join_count' ;
    public const string JOIN_MULTIPLE   = 'join_multiple' ;
    public const string REVISION        = 'revision' ;
    public const string TRANSLATE       = 'translate' ;
    public const string URL             = 'url' ;
    public const string UNIQUE_NAME     = 'unique_name' ;
    public const string WRAP            = 'wrap' ;

    /**
     * The filters a field of a projection may ask for (`Field::FILTER`), read by
     * {@see \oihana\arango\db\helpers\aqlFields()}. Any other one, {@see DEFAULT} apart, serves the value as it
     * is stored, and `doctor` tells it.
     *
     * @var list<string>
     */
    public const array PROJECTED =
    [
        self::ARRAY       ,
        self::ARRAY_COUNT ,
        self::ARRAY_FIRST ,
        self::BOOL        ,
        self::DATETIME    ,
        self::DISTANCE    ,
        self::DOCUMENT    ,
        self::EDGE        ,
        self::EDGES       ,
        self::EDGES_COUNT ,
        self::ID          ,
        self::JOIN        ,
        self::JOINS       ,
        self::JOINS_COUNT ,
        self::MAP         ,
        self::NUMBER      ,
        self::REVISION    ,
        self::TRANSLATE   ,
        self::UNIQUE_NAME ,
        self::URL         ,
        self::WRAP        ,
    ] ;
}
