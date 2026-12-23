<?php

namespace tests\oihana\arango\models\helpers;

use UnexpectedValueException;

use PHPUnit\Framework\TestCase;

use oihana\arango\db\enums\AQL;
use oihana\arango\enums\Arango;
use oihana\arango\enums\Field;

use function oihana\arango\models\helpers\enterRelation;

/**
 * The trail of the relations being projected — {@see enterRelation()}.
 *
 * @package tests\oihana\arango\models\helpers
 * @author  Marc Alcaraz
 */
final class EnterRelationTest extends TestCase
{
    private const array AUTHOR = [ AQL::MODEL => 'authors' ] ;

    private const array BOOKS = [ AQL::MODEL => 'books' ] ;

    public function testTheInitOfTheRequestIsKept() :void
    {
        $init = enterRelation( 'author' , self::AUTHOR , [ AQL::SKIN => 'full' ] ) ;

        $this->assertSame( [ AQL::SKIN => 'full' , Arango::RELATION_TRAIL => [ self::AUTHOR ] ] , $init ) ;
    }

    public function testARelationThatLeadsBackToItselfIsRefused() :void
    {
        $init = enterRelation( 'books' , self::BOOKS , enterRelation( 'author' , self::AUTHOR ) ) ;

        $this->expectException( UnexpectedValueException::class ) ;
        $this->expectExceptionMessage( 'The relation "author" leads back to itself' ) ;

        enterRelation( 'author' , self::AUTHOR , $init ) ;
    }

    /**
     * The variable of a projection is drawn at random : it does not tell two relations apart.
     */
    public function testTheVariableOfTheProjectionIsNotPartOfTheDefinition() :void
    {
        $init = enterRelation( 'author' , [ ...self::AUTHOR , Field::UNIQUE => 'author_1' ] ) ;

        $this->expectException( UnexpectedValueException::class ) ;

        enterRelation( 'author' , [ ...self::AUTHOR , Field::UNIQUE => 'author_2' ] , $init ) ;
    }

    public function testTheSameModelWithItsOwnFieldsIsAnotherRelation() :void
    {
        $short = [ ...self::AUTHOR , AQL::FIELDS => [ 'name' => [] ] ] ;
        $init  = enterRelation( 'author' , $short , enterRelation( 'author' , self::AUTHOR ) ) ;

        $this->assertSame( [ self::AUTHOR , $short ] , $init[ Arango::RELATION_TRAIL ] ) ;
    }

    /**
     * Two relations side by side start from the same init : neither sees the other.
     */
    public function testTwoRelationsSideBySideMayShareADefinition() :void
    {
        $init = [ AQL::SKIN => 'full' ] ;

        $this->assertSame( enterRelation( 'author' , self::AUTHOR , $init ) , enterRelation( 'editor' , self::AUTHOR , $init ) ) ;
    }
}
