<?php

namespace tests\oihana\arango\controllers\mocks;

use Closure;

use Psr\Http\Message\ServerRequestInterface as Request;

use oihana\arango\controllers\ArrayPropertyController;

/**
 * An {@see ArrayPropertyController} that records every call to the hooks that surround a
 * write, and optionally runs a closure inside them.
 *
 * The closure of the post-write hook is what lets a test pin the **ordering** rather than merely the
 * existence of the hook: mutating the model's canned document from inside it, then
 * asserting the mutation is visible in the response, proves the hook ran before the
 * body was built.
 *
 * @package tests\oihana\arango\controllers\mocks
 * @author  Marc Alcaraz
 */
class RecordingArrayPropertyController extends ArrayPropertyController
{
    /**
     * The inits handed to the pre-write hook, in call order.
     * @var array<int,array>
     */
    public array $writes = [] ;

    /**
     * The documents handed to the post-write hook, in call order.
     * @var array<int,?object>
     */
    public array $written = [] ;

    /**
     * An optional side effect to run inside the pre-write hook, which answers the init to write with.
     * @var ?Closure
     */
    public ?Closure $onBeforeWrite = null ;

    /**
     * An optional side effect to run inside the post-write hook.
     * @var ?Closure
     */
    public ?Closure $onWrite = null ;

    /**
     * The inits handed to the post-write hook, in call order.
     * @var array<int,array>
     */
    public array $writtenInits = [] ;

    /**
     * @inheritDoc
     */
    protected function afterArrayWrite( ?Request $request , array $args , array $init , ?object $document ) : void
    {
        $this->written[]      = $document ;
        $this->writtenInits[] = $init ;

        if ( $this->onWrite instanceof Closure )
        {
            ( $this->onWrite )( $document ) ;
        }
    }

    /**
     * @inheritDoc
     */
    protected function beforeArrayWrite( ?Request $request , array $args , array &$write ) : void
    {
        $this->writes[] = $write ;

        if ( $this->onBeforeWrite instanceof Closure )
        {
            $write = ( $this->onBeforeWrite )( $write ) ;
        }
    }
}
