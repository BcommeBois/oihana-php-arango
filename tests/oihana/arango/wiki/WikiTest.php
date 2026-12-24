<?php

namespace tests\oihana\arango\wiki;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Holds the pages of the wiki to the code : what they import exists, the constants and methods they name too, and their
 * links lead somewhere.
 */
#[CoversNothing]
final class WikiTest extends TestCase
{
    /**
     * The namespaces of the optional packages, which are not installed here.
     *
     * @var array<int, string>
     */
    private const array OPTIONAL = [ 'oihana\\validations\\' ] ;

    private const string ROOT = __DIR__ . '/../../../..' ;

    /**
     * The anchors of the pages already read.
     *
     * @var array<string, array<int, string>>
     */
    private static array $anchors = [] ;

    /**
     * The classes of the library, by short name.
     *
     * @var array<string, array<int, class-string>>
     */
    private static array $classes = [] ;

    /**
     * @return array<string, array{string}>
     */
    public static function pages() :array
    {
        $root  = (string) realpath( self::ROOT ) ;
        $pages = [ 'README.md' => [ $root . '/README.md' ] ] ;

        foreach ( self::files( $root . '/wiki' , 'md' ) as $path )
        {
            $pages[ substr( $path , strlen( $root ) + 1 ) ] = [ $path ] ;
        }

        ksort( $pages ) ;

        return $pages ;
    }

    #[DataProvider( 'pages' )]
    public function testWhatAPageImportsExists( string $page ) :void
    {
        $missing = [] ;

        foreach ( self::imports( $page ) as [ $name , $isFunction ] )
        {
            if ( !( $isFunction ? function_exists( $name ) : self::isType( $name ) ) )
            {
                $missing[] = $name ;
            }
        }

        $this->assertSame( [] , $missing ) ;
    }

    #[DataProvider( 'pages' )]
    public function testWhatAPageNamesInAClassExists( string $page ) :void
    {
        $imported = [] ;

        foreach ( self::imports( $page ) as [ $name , $isFunction ] )
        {
            if ( !$isFunction )
            {
                $imported[ self::shortName( $name ) ][] = $name ;
            }
        }

        preg_match_all( '/(?<![\w\\\\$])([A-Z]\w+)::([A-Za-z_]\w*)\b(?!\s*\()/' , (string) file_get_contents( $page ) , $matches , PREG_SET_ORDER ) ;

        $missing = [] ;

        foreach ( $matches as [ $member , $class , $name ] )
        {
            // A class of the host application is known neither to the page nor to the library : it is not read.
            $candidates = array_filter( $imported[ $class ] ?? self::classes()[ $class ] ?? [] , self::isType( ... ) ) ;

            if ( $name !== 'class' && $candidates !== [] && !array_any( $candidates , static fn( string $type ) :bool => self::hasMember( $type , $name ) ) )
            {
                $missing[ $member ] = $member ;
            }
        }

        $this->assertSame( [] , array_values( $missing ) ) ;
    }

    #[DataProvider( 'pages' )]
    public function testTheLinksOfAPageLeadSomewhere( string $page ) :void
    {
        $broken = [] ;

        preg_match_all( '/\]\(([^)\s]+)\)/' , (string) preg_replace( '/`[^`\n]*`/' , '' , self::prose( $page ) ) , $matches ) ;

        foreach ( $matches[ 1 ] as $link )
        {
            if ( preg_match( '/^[a-z]+:/' , $link ) === 1 ) // an address outside the repository.
            {
                continue ;
            }

            [ $path , $anchor ] = [ ...explode( '#' , $link , 2 ) , null ] ;

            $target = $path === '' ? $page : realpath( dirname( $page ) . '/' . $path ) ;

            if ( $target === false || ( $anchor !== null && str_ends_with( $target , '.md' ) && !in_array( rawurldecode( $anchor ) , self::anchors( $target ) , true ) ) )
            {
                $broken[] = $link ;
            }
        }

        $this->assertSame( [] , $broken ) ;
    }

    /**
     * Lists the anchors of a page, as GitHub writes them from its headings.
     *
     * @return array<int, string>
     */
    private static function anchors( string $page ) :array
    {
        if ( !isset( self::$anchors[ $page ] ) )
        {
            preg_match_all( '/^#{1,6}\s+(.+?)\s*$/m' , self::prose( $page ) , $matches ) ;

            $anchors = [] ;
            $seen    = [] ;

            foreach ( $matches[ 1 ] as $heading )
            {
                $text   = mb_strtolower( (string) preg_replace( '/\[([^\]]*)\]\([^)]*\)/' , '$1' , $heading ) ) ;
                $anchor = str_replace( ' ' , '-' , (string) preg_replace( '/[^\p{L}\p{N}\p{M}\s_-]/u' , '' , $text ) ) ;
                $rank   = $seen[ $anchor ] ?? 0 ;

                $seen[ $anchor ] = $rank + 1 ;
                $anchors[]       = $rank === 0 ? $anchor : $anchor . '-' . $rank ;
            }

            self::$anchors[ $page ] = $anchors ;
        }

        return self::$anchors[ $page ] ;
    }

    /**
     * @return array<string, array<int, class-string>>
     */
    private static function classes() :array
    {
        if ( self::$classes === [] )
        {
            $source = realpath( self::ROOT ) . '/src/' ;

            foreach ( self::files( $source , 'php' ) as $path )
            {
                $name = str_replace( '/' , '\\' , substr( $path , strlen( $source ) , -4 ) ) ;

                if ( ctype_upper( self::shortName( $name )[ 0 ] ) && self::isType( $name ) )
                {
                    self::$classes[ self::shortName( $name ) ][] = $name ;
                }
            }
        }

        return self::$classes ;
    }

    /**
     * @return array<int, string>
     */
    private static function files( string $directory , string $extension ) :array
    {
        $files = [] ;

        foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $directory , FilesystemIterator::SKIP_DOTS ) ) as $file )
        {
            if ( $file->getExtension() === $extension )
            {
                $files[] = $file->getPathname() ;
            }
        }

        return $files ;
    }

    /**
     * @param class-string $type
     */
    private static function hasMember( string $type , string $name ) :bool
    {
        $class = new ReflectionClass( $type ) ;

        return $class->hasConstant( $name ) || $class->hasMethod( $name ) ;
    }

    /**
     * Lists what a page imports from the oihana packages : the name, and whether it is a function.
     *
     * @return array<int, array{string, bool}>
     */
    private static function imports( string $page ) :array
    {
        preg_match_all( '/^\s*use\s+(function\s+)?(oihana\\\\[\w\\\\]+)\s*;/m' , (string) file_get_contents( $page ) , $matches , PREG_SET_ORDER ) ;

        $imports = [] ;

        foreach ( $matches as [ , $function , $name ] )
        {
            if ( !array_any( self::OPTIONAL , static fn( string $package ) :bool => str_starts_with( $name , $package ) ) )
            {
                $imports[] = [ $name , $function !== '' ] ;
            }
        }

        return $imports ;
    }

    /**
     * @phpstan-assert-if-true class-string $name
     */
    private static function isType( string $name ) :bool
    {
        return class_exists( $name ) || interface_exists( $name ) || trait_exists( $name ) || enum_exists( $name ) ;
    }

    /**
     * Returns a page without its blocks of code.
     */
    private static function prose( string $page ) :string
    {
        return (string) preg_replace( '/^([ >]*)```.*?^[ >]*```[ ]*$/ms' , '' , (string) file_get_contents( $page ) ) ;
    }

    private static function shortName( string $name ) :string
    {
        return substr( (string) strrchr( '\\' . $name , '\\' ) , 1 ) ;
    }
}
