<?php
namespace tests\oihana\arango\migrations\fixtures\retry ;
use Closure ;
use oihana\arango\migrations\Migration ;
/** Runs what the test gives it, so that one version can fail, then succeed. */
class Version20260701000000_First extends Migration
{
    public static ?Closure $during = null ;
    public static array $ran = [] ;
    public function description() : string { return 'first' ; }
    public function up()   : void { self::$ran[] = 'first.up' ; if ( self::$during ) { ( self::$during )() ; } }
    public function down() : void { self::$ran[] = 'first.down' ; }
}
