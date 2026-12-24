<?php

namespace oihana\arango\models\enums;

use oihana\reflect\traits\ConstantsTrait;

class Facet
{
    use ConstantsTrait ;

    public const string AGG               = 'facet_agg' ;
    public const string ALT               = 'facet_alt' ;
    public const string ARRAY_COMPLEX     = 'facet_array_complex' ;
    public const string DISTINCT          = 'facet_distinct' ;
    public const string EDGE              = 'facet_edge' ;
    public const string EDGE_AGGREGATE    = 'facet_edge_aggregate' ;
    public const string EDGE_COMPLEX      = 'facet_edge_complex' ;
    public const string EXPRESSION        = 'facet_expression' ;
    public const string FIELD             = 'facet_field' ;
    public const string IN                = 'facet_in' ;
    public const string JOIN              = 'facet_join' ;
    public const string JOIN_AGGREGATE    = 'facet_join_aggregate' ;
    public const string JOIN_COMPLEX      = 'facet_join_complex' ;
    public const string LIMIT             = 'facet_limit' ;
    public const string LOGIC             = 'facet_logic' ;
    public const string LIST              = 'facet_list' ;
    public const string LIST_FIELD        = 'facet_list_field' ;
    public const string LIST_FIELD_SORTED = 'facet_list_field_sorted' ;
    public const string OP                = 'facet_op' ;
    public const string PROPERTY          = 'facet_property' ;
    public const string TYPE              = 'facet_type' ;
    public const string VALUE             = 'facet_value' ;

    /**
     * The values {@see TYPE} may take. Another one is read as a {@see FIELD}, without a word.
     */
    public const array TYPES =
    [
        self::ARRAY_COMPLEX     ,
        self::EDGE              ,
        self::EDGE_AGGREGATE    ,
        self::EDGE_COMPLEX      ,
        self::FIELD             ,
        self::IN                ,
        self::JOIN              ,
        self::JOIN_AGGREGATE    ,
        self::JOIN_COMPLEX      ,
        self::LIST              ,
        self::LIST_FIELD        ,
        self::LIST_FIELD_SORTED ,
    ] ;
}
