<?php

namespace oihana\arango\models\traits\documents;

use ReflectionException;
use Throwable;

use DI\DependencyException;
use DI\NotFoundException;

use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;

use oihana\arango\clients\exceptions\ArangoException;
use oihana\arango\db\enums\AQL;
use oihana\arango\db\enums\Clause;
use oihana\arango\enums\Arango;
use oihana\arango\models\traits\aql\BindTrait;
use oihana\arango\models\traits\ArangoTrait;

use oihana\enums\Char;

use oihana\exceptions\BindException;
use oihana\exceptions\UnsupportedOperationException;

use oihana\models\enums\ModelParam;
use oihana\models\traits\signals\HasDeleteSignals;

use function oihana\arango\db\operations\aqlFilter;
use function oihana\arango\db\operations\aqlFor;
use function oihana\arango\db\operations\aqlRemove;
use function oihana\arango\db\operations\aqlReturn;
use function oihana\arango\db\operators\in;

use function oihana\arango\models\helpers\documentAlias;
use function oihana\arango\models\helpers\edges\resolveEdges;
use function oihana\core\arrays\unique;
use function oihana\core\strings\compile;
use function oihana\core\strings\key;

use org\schema\constants\Schema;

use oihana\models\notices\AfterDelete;
use oihana\models\notices\BeforeDelete;

trait DocumentsDeleteTrait
{
    use ArangoTrait ,
        BindTrait ,
        HasDeleteSignals ;

    /**
     * Deletes an document or a set of documents in the model.
     *
     * With one value, it returns the deleted document, or `null` when nothing matched. When that value is shared by several
     * documents (`Arango::KEY => 'shelf'`), they are all deleted and it returns their list. With several values, it always
     * returns a list, empty when nothing matched. The `afterDelete` signal carries what the method returns.
     *
     * @param array $init The optional setting definition :
     * - value (mixed) : The value of the key to identify the document to remove in the collection.
     * - key (string|null) : The key attribute to target (default _key)
     * - docRef (string|null) : The name of the document in the conditions (default "doc"), `prefix` is read too
     * - conditions (array|null) : The AQL predicates the document must also meet
     * - binds (array|null) : The values of the variables of these predicates
     *
     * @return null|array|object
     *
     * @throws ArangoException
     * @throws BindException
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws UnsupportedOperationException
     * @throws Throwable
     */
    public function delete( array $init = [] ) :null|array|object
    {
        // Important: enforce the DI container to generates the edges references.
        resolveEdges( $this->edges , $this->container ) ;

        $this->beforeDelete?->emit( new BeforeDelete
        (
            target  : $this ,
            context : $init
        )) ;

        $result   = null ;
        $bindVars = $init[ Arango::BINDS ] ?? [] ;
        $values   = $init[ Arango::VALUE ] ?? [] ;

        if( !is_array( $values ) )
        {
            $values = [ $values ] ;
        }

        $values = unique ( $values ) ;
        $count  = count  ( $values ) ;

        if( $count > 0 )
        {
            $conditions = $init[ Arango::CONDITIONS ] ?? [] ;
            $key        = $init[ Arango::KEY        ] ?? Schema::_KEY ;
            $docRef     = $init[ Arango::DOC_REF    ] ?? $init[ Arango::PREFIX ] ?? AQL::DOC ;
            $docKey     = key( $key , $docRef ) ;

            $in = [] ;
            foreach( $values as $value )
            {
                $in[] = $this->bind( $value , $bindVars ) ;
            }

            $in = Char::LEFT_BRACKET . implode( Char::COMMA , $in ) . Char::RIGHT_BRACKET ;

            $query = compile
            ([
                aqlFor    ( [ AQL::IN => $this->bindCollection( $bindVars ) ] ) , // FOR doc in @@collection
                documentAlias( $docRef ) , // LET user = doc, when the call names the document
                aqlFilter ( [ in( $docKey , $in ) , ...$conditions ] ) , // FILTER doc.key in [ ...values ]
                aqlRemove ( [ AQL::COLLECTION => $this->collection ] ) , // REMOVE { _key: doc.[_key] } IN @@collection
                aqlReturn ( Clause::OLD                    ) , // RETURN OLD
            ]);

            // echo 'delete : ' . $query . PHP_EOL;
            // echo 'binds  : ' . json_encode( $bindVars ) . PHP_EOL;

            $debug = $init[ ModelParam::DEBUG ] ?? false ;
            if( $debug === true )
            {
                $this->debugQuery( __METHOD__ , $query , $bindVars ) ;
            }

            // FOR doc IN @@collection
            // FILTER doc.[_key] IN [ @key , .... ] [ && ...conditions ]
            // REMOVE { _key: doc.[_key] } IN @@collection
            // RETURN OLD

            $documents = $this->getDocuments( $query , $bindVars ) ;

            // One value can match several documents when the key is shared : every one of them is returned and announced.
            $result = $count === 1 && count( $documents ) < 2 ? ( $documents[ 0 ] ?? null ) : $documents ;
        }

        $this->afterDelete?->emit( new AfterDelete
        (
            data    : $result ,
            target  : $this   ,
            context : $init
        )) ;

        return $result ;
    }
}