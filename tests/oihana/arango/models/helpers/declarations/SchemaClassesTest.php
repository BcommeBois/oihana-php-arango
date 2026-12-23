<?php

namespace tests\oihana\arango\models\helpers\declarations;

use Closure;

use org\schema\CreativeWork;
use org\schema\creativeWork\Article;
use org\schema\creativeWork\Book;
use org\schema\helpers\SchemaResolver;

use PHPUnit\Framework\Attributes\CoversFunction;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function oihana\arango\models\helpers\declarations\schemaClasses;

/**
 * Unit coverage for {@see schemaClasses()}.
 */
#[CoversFunction( 'oihana\arango\models\helpers\declarations\schemaClasses' )]
final class SchemaClassesTest extends TestCase
{
    /**
     * @return iterable<string, array{ null|string|Closure|SchemaResolver , array<int, string> }>
     */
    public static function schemas() :iterable
    {
        yield 'no schema'               => [ null , [] ] ;
        yield 'an empty name'           => [ '' , [] ] ;
        yield 'a name'                  => [ Book::class , [ Book::class ] ] ;
        yield 'a name no class has'     => [ 'acme\Gone' , [ 'acme\Gone' ] ] ;
        yield 'a closure'               => [ fn() => Book::class , [] ] ;
        yield 'a resolver'              => [ new SchemaResolver( 'type' , [ 'book' => Book::class , 'post' => Article::class ] , CreativeWork::class ) , [ Book::class , Article::class , CreativeWork::class ] ] ;
        yield 'a resolver, no default'  => [ new SchemaResolver( 'type' , [ 'book' => Book::class ] ) , [ Book::class ] ] ;
        yield 'the same class twice'    => [ new SchemaResolver( 'type' , [ 'book' => Book::class , 'ebook' => Book::class ] , Book::class ) , [ Book::class ] ] ;
    }

    /**
     * @param null|string|Closure|SchemaResolver $schema   The schema of the model.
     * @param array<int, string>                 $expected The classes.
     */
    #[DataProvider( 'schemas' )]
    public function testListsTheClassesADocumentCanGet( null|string|Closure|SchemaResolver $schema , array $expected ) :void
    {
        $this->assertSame( $expected , schemaClasses( $schema ) ) ;
    }
}
