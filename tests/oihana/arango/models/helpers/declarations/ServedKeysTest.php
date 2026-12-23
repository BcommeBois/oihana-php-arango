<?php

namespace tests\oihana\arango\models\helpers\declarations;

use DI\Container;

use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

use oihana\arango\db\enums\AQL;
use oihana\arango\enums\Field;
use oihana\arango\enums\Filter;
use oihana\arango\models\Documents;

use PHPUnit\Framework\Attributes\CoversFunction;
use PHPUnit\Framework\TestCase;

use function oihana\arango\models\helpers\declarations\servedKeys;

/**
 * Unit coverage for {@see servedKeys()}.
 */
#[CoversFunction( 'oihana\arango\models\helpers\declarations\servedKeys' )]
final class ServedKeysTest extends TestCase
{
    /**
     * @param array<string, mixed> $init The options of the model.
     *
     * @return Documents
     */
    private function model( array $init ) :Documents
    {
        $container = new Container() ;
        $container->set( LoggerInterface::class , new NullLogger() ) ;

        return new Documents( $container , [ AQL::COLLECTION => 'books' , AQL::LAZY => false , ...$init ] ) ;
    }

    public function testAModelWithoutProjectionServesNoKnownKey() :void
    {
        $this->assertSame( [] , servedKeys( $this->model( [] ) ) ) ;
    }

    public function testReadsTheFieldsAndEachSkin() :void
    {
        $model = $this->model
        ([
            AQL::FIELDS      => [ '_key' => Filter::DEFAULT , 'name' => null , 'author' => [ Field::FILTER => Filter::EDGE , Field::SKINS => [ 'full' ] ] ] ,
            AQL::SKIN_FIELDS => [ 'card' => [ 'name' => null , 'cover' => Filter::DEFAULT ] , '*' => [ 'isbn' => Filter::DEFAULT ] ] ,
        ]) ;

        $this->assertSame( [ '_key' , 'name' , 'author' , 'cover' , 'isbn' ] , servedKeys( $model ) ) ;
    }

    /**
     * No class builds the rows of a raw skin, so nothing is dropped from them.
     */
    public function testLeavesOutWhatOnlyARawSkinServes() :void
    {
        $model = $this->model
        ([
            AQL::RAW_SKINS   => [ 'board' ] ,
            AQL::FIELDS      => [ 'name' => null , 'total' => [ Field::SKINS => [ 'board' ] ] , 'stock' => [ Field::SKINS => [ 'board' , 'full' ] ] ] ,
            AQL::SKIN_FIELDS => [ 'board' => [ 'share' => Filter::DEFAULT ] ] ,
        ]) ;

        $this->assertSame( [ 'name' , 'stock' ] , servedKeys( $model ) ) ;
    }
}
