<?php

namespace oihana\arango\models\traits\aql;

use oihana\arango\db\enums\AQL;
use oihana\arango\enums\Arango;
use oihana\enums\Char;
use oihana\exceptions\BindException;

use org\schema\constants\Prop;

use function oihana\arango\db\operators\in;
use function oihana\core\strings\key ;

/**
 * Inject the 'prepareActive' method to generates the `doc.active IN [true,1]` or `doc.active IN [false,0]` predicate in an AQL query.
 */
trait ActiveTrait
{
    /**
     * @var bool
     */
    public bool $activable = false ;

    /**
     * Initialize the activable flag to check if the documents are 'active' or not.
     * @param array $init
     * @return static
     */
    public function initializeActivable( array $init = [] ):static
    {
        $this->activable = $init[ Arango::ACTIVABLE ] ?? false ;
        return $this;
    }

    /**
     * Prepare the 'active' variable.
     *
     * For the server, `true` and `1` are two different values : both are active, as `false` and `0` are both inactive.
     * A document without the attribute is neither.
     *
     * @param array $init
     * @param array|null $binds
     * @param string $docRef
     * @return string|null
     * @throws BindException
     */
    public function prepareActive
    (
         array $init   = [] ,
        ?array &$binds = null ,
        string $docRef = AQL::DOC
    )
    :?string
    {
        if( !$this->activable )
        {
            return Char::EMPTY ;
        }

        $active = $init[ Arango::ACTIVE ] ?? null ;
        return is_null( $active ) ? Char::EMPTY : in
        (
            key( Arango::ACTIVE , $docRef ) ,
            $this->bind( $active ? [ true , 1 ] : [ false , 0 ] , $binds , Prop::ACTIVE )
        ) ;
    }
}
