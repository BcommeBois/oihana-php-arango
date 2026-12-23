<?php
namespace tests\oihana\arango\migrations\fixtures\retry ;
use oihana\arango\migrations\Migration ;
/** Must wait for the first version. Writes its trace in the same list, to read the order. */
class Version20260702000000_Second extends Migration
{
    public function description() : string { return 'second' ; }
    public function up()   : void { Version20260701000000_First::$ran[] = 'second.up' ; }
    public function down() : void { Version20260701000000_First::$ran[] = 'second.down' ; }
}
