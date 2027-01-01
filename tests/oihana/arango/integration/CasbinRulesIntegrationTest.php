<?php

namespace tests\oihana\arango\integration;

use Throwable;

use Casbin\Enforcer;
use Casbin\Exceptions\CasbinException;
use Casbin\Model\Model;

use DI\Container;

use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

use oihana\arango\auth\CasbinPolicySync;
use oihana\arango\casbin\ArangoCasbinAdapter;
use oihana\arango\clients\Database;
use oihana\arango\clients\exceptions\ArangoException;
use oihana\arango\db\ArangoDB;
use oihana\arango\db\enums\AQL;
use oihana\arango\db\enums\ArangoConfig;
use oihana\arango\enums\Arango;
use oihana\arango\models\Documents;
use oihana\arango\models\Edges;
use oihana\auth\enums\EdgeSyncType;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

use tests\oihana\arango\auth\mocks\UnstableDocuments;

use function oihana\init\initConfig;

/**
 * Live validation of the Casbin rules : what the `rbac` collection holds after each write, and what an enforcer that
 * starts afterwards answers. The memory of the enforcer that wrote proves nothing, it can differ from the collection.
 *
 * Skipped when no ArangoDB is reachable (see {@see IntegrationTestCase}).
 *
 * @group integration
 */
#[Group( 'integration' )]
final class CasbinRulesIntegrationTest extends IntegrationTestCase
{
    protected static string $database = 'oihana_casbin_rules_it' ;

    private const array COLLECTIONS = [ 'permissions' , 'policies' , 'rbac' , 'roles' , 'services' , 'users' ] ;

    private const int EDGE_TYPE = 3 ;

    private const array EDGES =
    [
        'policy_has_permissions'  => [ 'policies' , 'permissions' ] ,
        'role_has_permissions'    => [ 'roles'    , 'permissions' ] ,
        'role_has_policies'       => [ 'roles'    , 'policies'    ] ,
        'service_has_permissions' => [ 'services' , 'permissions' ] ,
        'service_has_policies'    => [ 'services' , 'policies'    ] ,
        'user_has_permissions'    => [ 'users'    , 'permissions' ] ,
        'user_has_roles'          => [ 'users'    , 'roles'       ] ,
    ] ;

    private const string MODEL = <<<'CONF'
    [request_definition]
    r = sub, dom, obj, act

    [policy_definition]
    p = sub, dom, obj, act, eft

    [role_definition]
    g = _, _, _

    [policy_effect]
    e = some(where (p.eft == allow)) && !some(where (p.eft == deny))

    [matchers]
    m = g(r.sub, p.sub, r.dom) && r.dom == p.dom && r.obj == p.obj && r.act == p.act
    CONF;

    private ArangoDB $arango ;

    /**
     * @var array<string, Documents|Edges>
     */
    private array $models = [] ;

    private UnstableDocuments $rbac ;

    /**
     * @throws ArangoException
     */
    protected static function seed( Database $db ) :void
    {
        foreach( self::COLLECTIONS as $name )
        {
            $db->collection( $name )->create() ;
        }

        foreach( array_keys( self::EDGES ) as $name )
        {
            $db->collection( $name )->create( [ 'type' => self::EDGE_TYPE ] ) ;
        }
    }

    /**
     * @throws Throwable
     */
    protected function setUp() :void
    {
        parent::setUp() ;

        foreach( [ ...self::COLLECTIONS , ...array_keys( self::EDGES ) ] as $name )
        {
            self::$db->collection( $name )->truncate() ;
        }

        $config = initConfig( basePath: dirname( __DIR__ , 4 ) . DIRECTORY_SEPARATOR . 'configs' ) ;
        $arango = is_array( $config[ 'arango' ] ?? null ) ? $config[ 'arango' ] : [] ;

        $container = new Container() ;
        $container->set( LoggerInterface::class , new NullLogger() ) ;

        $this->arango = new ArangoDB( [ ...$arango , ArangoConfig::DATABASE => self::$database ] , new NullLogger() ) ;

        $base = [ Arango::DATABASE => $this->arango , AQL::LAZY => false ] ;

        foreach( self::COLLECTIONS as $name )
        {
            $this->models[ $name ] = new UnstableDocuments( $container , [ ...$base , AQL::COLLECTION => $name ] ) ;
        }

        foreach( self::EDGES as $name => [ $from , $to ] )
        {
            $this->models[ $name ] = new Edges( $container , [ ...$base , AQL::COLLECTION => $name , AQL::FROM => $this->models[ $from ] , AQL::TO => $this->models[ $to ] ] ) ;
        }

        $this->rbac = $this->models[ 'rbac' ] ;
    }

    // ----------------------------------------------------------- the adapter

    public function testARemovalThatFailsIsNeverAnnouncedAsDone() :void
    {
        $this->rule( 'r1' , [ 'alice' , 'api' , '/users' , 'DELETE' , 'allow' ] ) ;

        $this->rbac->undeletable = [ 'r1' ] ;

        $enforcer = $this->enforcer() ;

        foreach( [ fn() => $enforcer->removePolicy( 'alice' , 'api' , '/users' , 'DELETE' , 'allow' ) , fn() => $enforcer->removeFilteredPolicy( 0 , 'alice' ) ] as $removal )
        {
            try
            {
                $removal() ;
                $this->fail( 'A removal that fails must throw.' ) ;
            }
            catch( CasbinException $exception )
            {
                $this->assertStringContainsString( 'still apply' , $exception->getMessage() ) ;
                $this->assertStringContainsString( 'alice'       , $exception->getMessage() ) ;
                $this->assertSame( 'connection lost' , $exception->getPrevious()?->getMessage() ) ;
            }
        }

        // The memory of the enforcer and the collection agree : the right is still there.
        $this->assertTrue( $enforcer->enforce( 'alice' , 'api' , '/users' , 'DELETE' ) ) ;
        $this->assertTrue( $this->enforcer()->enforce( 'alice' , 'api' , '/users' , 'DELETE' ) ) ;
    }

    public function testEveryRuleOfABatchIsTriedBeforeTheFailureIsThrown() :void
    {
        $rules =
        [
            [ 'alice' , 'api' , '/a' , 'GET' , 'allow' ] ,
            [ 'alice' , 'api' , '/b' , 'GET' , 'allow' ] ,
            [ 'alice' , 'api' , '/c' , 'GET' , 'allow' ] ,
        ] ;

        foreach( $rules as $index => $rule )
        {
            $this->rule( "r$index" , $rule ) ;
        }

        $this->rbac->undeletable = [ 'r1' ] ;

        try
        {
            $this->enforcer()->removePolicies( $rules ) ;
            $this->fail( 'A removal that fails must throw.' ) ;
        }
        catch( CasbinException )
        {
            $this->assertSame( [ 'p,alice,api,/b,GET,allow' ] , $this->rules() ) ;
        }
    }

    public function testAnUpdateIsWritten() :void
    {
        $enforcer = $this->enforcer() ;

        $enforcer->addPolicy( 'alice' , 'api' , '/users' , 'DELETE' , 'allow' ) ;
        $enforcer->addPolicy( 'bob'   , 'api' , '/users' , 'DELETE' , 'allow' ) ;

        $this->assertTrue( $enforcer->updatePolicy( [ 'alice' , 'api' , '/users' , 'DELETE' , 'allow' ] , [ 'alice' , 'api' , '/users' , 'GET' , 'allow' ] ) ) ;

        $this->assertSame( [ 'p,alice,api,/users,GET,allow' , 'p,bob,api,/users,DELETE,allow' ] , $this->rules() ) ;

        $fresh = $this->enforcer() ;

        $this->assertFalse( $fresh->enforce( 'alice' , 'api' , '/users' , 'DELETE' ) ) ;
        $this->assertTrue ( $fresh->enforce( 'alice' , 'api' , '/users' , 'GET'    ) ) ;
        $this->assertTrue ( $fresh->enforce( 'bob'   , 'api' , '/users' , 'DELETE' ) ) ;
    }

    public function testSeveralRulesAreUpdatedAtOnce() :void
    {
        $enforcer = $this->enforcer() ;

        $enforcer->addPolicy( 'alice' , 'api' , '/a' , 'GET' , 'allow' ) ;
        $enforcer->addPolicy( 'bob'   , 'api' , '/b' , 'GET' , 'allow' ) ;

        $enforcer->updatePolicies
        (
            [ [ 'alice' , 'api' , '/a' , 'GET'  , 'allow' ] , [ 'bob' , 'api' , '/b' , 'GET'  , 'allow' ] ] ,
            [ [ 'alice' , 'api' , '/a' , 'POST' , 'allow' ] , [ 'bob' , 'api' , '/b' , 'POST' , 'allow' ] ]
        ) ;

        $this->assertSame( [ 'p,alice,api,/a,POST,allow' , 'p,bob,api,/b,POST,allow' ] , $this->rules() ) ;
    }

    public function testAnUpdateOfARuleTheCollectionDoesNotHoldWritesNothing() :void
    {
        $this->assertFalse( $this->enforcer()->updatePolicy( [ 'alice' , 'api' , '/a' , 'GET' , 'allow' ] , [ 'alice' , 'api' , '/a' , 'POST' , 'allow' ] ) ) ;
        $this->assertSame( [] , $this->rules() ) ;
    }

    /**
     * @return array<string, array{0:array<string>}>
     */
    public static function awkwardRules() :array
    {
        return
        [
            'a comma in a field'  => [ [ 'carol' , 'api' , '/x/{id:[0-9]{1,3}}' , 'GET' , 'allow' ] ] ,
            'an empty field'      => [ [ 'carol' , 'api' , '/x' , ''    , 'allow' ] ] ,
            'an empty last field' => [ [ 'carol' , 'api' , '/x' , 'GET' , ''      ] ] ,
            'a quote in a field'  => [ [ 'carol' , 'api' , '/x/"a' , 'GET' , 'allow' ] ] ,
            'a zero'              => [ [ 'carol' , 'api' , '0' , 'GET' , 'allow' ] ] ,
        ] ;
    }

    /**
     * @param array<string> $rule
     */
    #[DataProvider( 'awkwardRules' )]
    public function testARuleIsLoadedAsItWasWrittenAndLeavesTheOthersAlone( array $rule ) :void
    {
        $this->enforcer()->addPolicies( [ [ 'bob' , 'api' , '/ok' , 'GET' , 'allow' ] , $rule ] ) ;

        $fresh = $this->enforcer() ;

        $this->assertTrue( $fresh->hasPolicy( ...$rule ) ) ;
        $this->assertTrue( $fresh->enforce( 'bob' , 'api' , '/ok' , 'GET' ) ) ;
        $this->assertSame( $rule[ 4 ] === 'allow' , $fresh->enforce( 'carol' , 'api' , $rule[ 2 ] , $rule[ 3 ] ) ) ;

        $this->assertTrue( $fresh->removePolicy( ...$rule ) ) ;
        $this->assertSame( [ 'p,bob,api,/ok,GET,allow' ] , $this->rules() ) ;
    }

    public function testARuleStoredWithoutItsEmptyFieldIsLoadedAndRemoved() :void
    {
        $this->rule( 'r1' , [ 'bob'   , 'api' , '/ok' , 'GET' , 'allow' ] ) ;
        $this->rule( 'r2' , [ 'carol' , 'api' , '/x'  , 'GET' ] ) ;

        $enforcer = $this->enforcer() ;

        $this->assertTrue ( $enforcer->enforce( 'bob'   , 'api' , '/ok' , 'GET' ) ) ;
        $this->assertFalse( $enforcer->enforce( 'carol' , 'api' , '/x'  , 'GET' ) ) ; // no effect, no right

        $this->assertTrue( $enforcer->removePolicy( 'carol' , 'api' , '/x' , 'GET' , '' ) ) ;
        $this->assertSame( [ 'p,bob,api,/ok,GET,allow' ] , $this->rules() ) ;
    }

    public function testAFullLoadIsNoLongerFiltered() :void
    {
        $this->rule( 'r1' , [ 'bob' , 'api' , '/ok' , 'GET' , 'allow' ] ) ;

        $enforcer = $this->enforcer() ;

        $enforcer->loadFilteredPolicy( [ 'v0' => 'bob' ] ) ;
        $this->assertTrue( $enforcer->isFiltered() ) ;

        $enforcer->loadPolicy() ;
        $this->assertFalse( $enforcer->isFiltered() ) ;
    }

    // ----------------------------------------------------------- the sync

    public function testADeletedRoleLeavesNoRule() :void
    {
        $this->graph() ;
        $sync = $this->sync() ;

        $sync->inheritBaseRole( 'editor' ) ;
        $this->models[ 'role_has_permissions' ]->insertEdge( 'editor' , 'read'   ) ;
        $this->models[ 'user_has_roles'       ]->insertEdge( 'ann'    , 'editor' ) ;

        $this->assertCount( 3 , $this->rules() ) ;

        $this->models[ 'roles' ]->delete( [ Arango::VALUE => 'editor' ] ) ;

        $this->assertSame( [] , $this->rules() ) ;
    }

    public function testAUserKeepsARightAnotherPermissionStillGives() :void
    {
        $this->graph() ;
        $this->sync() ;

        $edges = $this->models[ 'user_has_permissions' ] ;

        $edges->insertEdge( 'ann' , 'read'  ) ;
        $edges->insertEdge( 'ann' , 'twin'  ) ;
        $edges->insertEdge( 'ann' , 'write' ) ;

        $edges->deleteEdge( 'ann' , 'read'  ) ;
        $edges->deleteEdge( 'ann' , 'write' ) ;
        $this->assertSame( [ 'p,u-ann,api,/a,GET,allow' ] , $this->rules() ) ;

        $edges->deleteEdge( 'ann' , 'twin' ) ;
        $this->assertSame( [] , $this->rules() ) ;
    }

    public function testADeletedPermissionLeavesTheRightAnotherOneStillGives() :void
    {
        $this->graph() ;
        $this->sync() ;

        $this->models[ 'user_has_permissions' ]->insertEdge( 'ann' , 'read' ) ;
        $this->models[ 'user_has_permissions' ]->insertEdge( 'ann' , 'twin' ) ;
        $this->models[ 'user_has_permissions' ]->insertEdge( 'bob' , 'read' ) ;
        $this->models[ 'role_has_permissions' ]->insertEdge( 'editor' , 'read' ) ;
        $this->models[ 'policy_has_permissions' ]->insertEdge( 'desk' , 'twin' ) ;
        $this->models[ 'role_has_policies'      ]->insertEdge( 'editor' , 'desk' ) ;

        $this->models[ 'permissions' ]->delete( [ Arango::VALUE => 'read' ] ) ;
        $this->assertSame( [ 'p,editor,api,/a,GET,allow' , 'p,u-ann,api,/a,GET,allow' ] , $this->rules() ) ;

        $this->models[ 'permissions' ]->delete( [ Arango::VALUE => 'twin' ] ) ;
        $this->assertSame( [] , $this->rules() ) ;
    }

    public function testTwoIdenticalPermissionsDeletedTogetherLeaveNoRule() :void
    {
        $this->graph() ;
        $this->sync() ;

        $this->models[ 'user_has_permissions' ]->insertEdge( 'ann' , 'read' ) ;
        $this->models[ 'user_has_permissions' ]->insertEdge( 'ann' , 'twin' ) ;

        $this->models[ 'permissions' ]->delete( [ Arango::VALUE => [ 'read' , 'twin' ] ] ) ;

        $this->assertSame( [] , $this->rules() ) ;
    }

    /**
     * @param array<string, mixed> $init What is deleted.
     */
    #[DataProvider( 'selectionsOfTwoPermissions' )]
    public function testPermissionsDeletedByAnotherAttributeLeaveNoRule( array $init ) :void
    {
        $this->graph() ;
        $this->sync() ;

        $this->models[ 'user_has_permissions' ]->insertEdge( 'ann'    , 'read'  ) ;
        $this->models[ 'user_has_permissions' ]->insertEdge( 'ann'    , 'twin'  ) ;
        $this->models[ 'role_has_permissions' ]->insertEdge( 'editor' , 'twin'  ) ;
        $this->models[ 'role_has_permissions' ]->insertEdge( 'editor' , 'write' ) ;

        $this->models[ 'permissions' ]->delete( $init ) ;

        $this->assertSame( [ 'p,editor,api,/a,PATCH,allow' ] , $this->rules() ) ;
        $this->assertSame( [ 'purge' , 'write' ] , $this->query( 'FOR p IN permissions SORT p._key RETURN p._key' ) ) ;
    }

    /**
     * @return array<string, array{ array<string, mixed> }>
     */
    public static function selectionsOfTwoPermissions() :array
    {
        return
        [
            'by their id'           => [ [ Arango::KEY => '_id'    , Arango::VALUE => [ 'permissions/read' , 'permissions/twin' ] ] ] ,
            'by a value they share' => [ [ Arango::KEY => 'action' , Arango::VALUE => 'GET' ] ] ,
        ] ;
    }

    public function testAPermissionAConditionKeepsKeepsItsRules() :void
    {
        $this->graph() ;
        $this->sync() ;

        $this->models[ 'user_has_permissions' ]->insertEdge( 'ann' , 'read'  ) ;
        $this->models[ 'user_has_permissions' ]->insertEdge( 'ann' , 'write' ) ;

        $this->models[ 'permissions' ]->delete
        ([
            Arango::BINDS      => [ 'action' => 'PATCH' ] ,
            Arango::CONDITIONS => [ 'doc.action == @action' ] ,
            Arango::VALUE      => [ 'read' , 'write' ] ,
        ]) ;

        $this->assertSame( [ 'p,u-ann,api,/a,GET,allow' ] , $this->rules() ) ;
        $this->assertSame( [ 'purge' , 'read' , 'twin' ] , $this->query( 'FOR p IN permissions SORT p._key RETURN p._key' ) ) ;
    }

    public function testADetachedPolicyTriesEveryRuleAndThrows() :void
    {
        $this->graph() ;
        $this->sync() ;

        $this->models[ 'policy_has_permissions' ]->insertEdge( 'desk' , 'read'  ) ;
        $this->models[ 'policy_has_permissions' ]->insertEdge( 'desk' , 'write' ) ;
        $this->models[ 'policy_has_permissions' ]->insertEdge( 'desk' , 'purge' ) ;
        $this->rule( 'r1' , [ 'editor' , 'api' , '/a' , 'GET'    , 'allow' ] ) ;
        $this->rule( 'r2' , [ 'editor' , 'api' , '/a' , 'PATCH'  , 'allow' ] ) ;
        $this->rule( 'r3' , [ 'editor' , 'api' , '/a' , 'DELETE' , 'allow' ] ) ;

        self::$db->collection( 'role_has_policies' )->insert( [ '_from' => 'roles/editor' , '_to' => 'policies/desk' ] ) ;

        $this->rbac->undeletable = [ 'r1' ] ;

        try
        {
            $this->models[ 'role_has_policies' ]->deleteEdge( 'editor' , 'desk' ) ;
            $this->fail( 'A removal that fails must throw.' ) ;
        }
        catch( CasbinException )
        {
            $this->assertSame( [ 'p,editor,api,/a,GET,allow' ] , $this->rules() ) ;
        }
    }

    public function testAPermissionStaysWhenItsRulesCannotBeRemovedAndTheDeletionCanBeTriedAgain() :void
    {
        $this->graph() ;
        $this->sync() ;

        $edges = $this->models[ 'user_has_permissions' ] ;

        $edges->insertEdge( 'ann' , 'read' ) ;
        $edges->insertEdge( 'bob' , 'read' ) ;

        $stuck = $this->query( 'FOR r IN rbac FILTER r.v0 == "u-ann" RETURN r._key' ) ;

        $this->rbac->undeletable = $stuck ;

        try
        {
            $this->models[ 'permissions' ]->delete( [ Arango::VALUE => 'read' ] ) ;
            $this->fail( 'A removal that fails must throw.' ) ;
        }
        catch( CasbinException )
        {
            $this->assertSame( [ 'p,u-ann,api,/a,GET,allow' ] , $this->rules() ) ;
            $this->assertSame( [ true ] , $this->query( 'RETURN DOCUMENT( "permissions/read" ) != null' ) ) ;
            $this->assertSame( [ 2 ]    , $this->query( 'RETURN LENGTH( user_has_permissions )' ) ) ;
        }

        $this->rbac->undeletable = null ;

        $this->models[ 'permissions' ]->delete( [ Arango::VALUE => 'read' ] ) ;

        $this->assertSame( [] , $this->rules() ) ;
        $this->assertSame( [ false ] , $this->query( 'RETURN DOCUMENT( "permissions/read" ) != null' ) ) ;
    }

    public function testADeletedPermissionLeavesNoRuleWhateverTheNumberOfHolders() :void
    {
        $this->graph() ;

        $holders = 1005 ;

        $this->query( "FOR i IN 1..$holders INSERT { _key : CONCAT( 'm' , i ) , identifier : CONCAT( 'u-m' , i ) } INTO users" ) ;
        $this->query( "FOR i IN 1..$holders INSERT { _from : CONCAT( 'users/m' , i ) , _to : 'permissions/read' } INTO user_has_permissions" ) ;
        $this->query( "FOR i IN 1..$holders INSERT { ptype : 'p' , v0 : CONCAT( 'u-m' , i ) , v1 : 'api' , v2 : '/a' , v3 : 'GET' , v4 : 'allow' } INTO rbac" ) ;

        $this->sync() ;
        $this->models[ 'permissions' ]->delete( [ Arango::VALUE => 'read' ] ) ;

        $this->assertSame( [] , $this->rules() ) ;
    }

    // ----------------------------------------------------------- helpers

    /**
     * An enforcer that has just read the collection.
     */
    private function enforcer() :Enforcer
    {
        $model = new Model() ;
        $model->loadModelFromText( self::MODEL ) ;

        return new Enforcer( $model , new ArangoCasbinAdapter( $this->rbac ) ) ;
    }

    /**
     * Two users, two roles, a policy, and four permissions, `read` and `twin` giving the same rule.
     */
    private function graph() :void
    {
        $documents =
        [
            'permissions' =>
            [
                [ '_key' => 'read'  , 'domain' => 'api' , 'object' => '/a' , 'action' => 'GET'    , 'effect' => 'allow' ] ,
                [ '_key' => 'twin'  , 'domain' => 'api' , 'object' => '/a' , 'action' => 'GET'    , 'effect' => 'allow' ] ,
                [ '_key' => 'write' , 'domain' => 'api' , 'object' => '/a' , 'action' => 'PATCH'  , 'effect' => 'allow' ] ,
                [ '_key' => 'purge' , 'domain' => 'api' , 'object' => '/a' , 'action' => 'DELETE' , 'effect' => 'allow' ] ,
            ] ,
            'policies' => [ [ '_key' => 'desk' , 'name' => 'desk' ] ] ,
            'roles'    => [ [ '_key' => 'editor' , 'identifier' => 'editor' , 'name' => 'editor' ] , [ '_key' => 'guest' , 'identifier' => 'guest' , 'name' => 'guest' ] ] ,
            'users'    => [ [ '_key' => 'ann' , 'identifier' => 'u-ann' ] , [ '_key' => 'bob' , 'identifier' => 'u-bob' ] ] ,
        ] ;

        foreach( $documents as $name => $rows )
        {
            foreach( $rows as $row )
            {
                self::$db->collection( $name )->insert( $row ) ;
            }
        }
    }

    /**
     * @return array<mixed>
     */
    private function query( string $aql ) :array
    {
        return $this->arango->prepare( [ 'query' => $aql ] )->execute()->getResult() ?? [] ;
    }

    /**
     * Writes a rule straight into the collection, under a known `_key`.
     *
     * @param array<string> $rule
     */
    private function rule( string $key , array $rule ) :void
    {
        $row = [ '_key' => $key , 'ptype' => 'p' ] ;

        foreach( $rule as $index => $value )
        {
            $row[ "v$index" ] = $value ;
        }

        self::$db->collection( 'rbac' )->insert( $row ) ;
    }

    /**
     * What the collection holds, a rule per line.
     *
     * @return array<string>
     */
    private function rules() :array
    {
        return $this->query( 'FOR r IN rbac LET rule = CONCAT_SEPARATOR( "," , r.ptype , r.v0 , r.v1 , r.v2 , r.v3 , r.v4 ) SORT rule RETURN rule' ) ;
    }

    /**
     * The live sync, listening to every relation.
     */
    private function sync() :CasbinPolicySync
    {
        // The policies serve their permissions, as the sync reads them.
        $policies = new class( $this->models ) extends Documents
        {
            /**
             * @param array<string, Documents|Edges> $models
             */
            public function __construct( private readonly array $models ) {}

            public function get( array $init = [] ) :?object
            {
                $key  = $init[ Arango::VALUE ] ;
                $keys = array_map
                (
                    static fn( object $edge ) :string => explode( '/' , $edge->_to )[ 1 ] ,
                    $this->models[ 'policy_has_permissions' ]->list( [ Arango::CONDITIONS => [ 'doc._from == @from' ] , Arango::BINDS => [ 'from' => "policies/$key" ] ] )
                ) ;

                return (object) [ '_key' => $key , 'permissions' => $this->models[ 'permissions' ]->list( [ Arango::CONDITIONS => [ 'doc._key IN @keys' ] , Arango::BINDS => [ 'keys' => $keys ] ] ) ] ;
            }
        } ;

        $sync = new CasbinPolicySync
        ([
            CasbinPolicySync::BASE_ROLE               => 'guest' ,
            CasbinPolicySync::DOMAIN                  => 'api' ,
            CasbinPolicySync::ENFORCER                => $this->enforcer() ,
            CasbinPolicySync::PERMISSIONS_MODEL       => $this->models[ 'permissions' ] ,
            CasbinPolicySync::POLICIES_MODEL          => $policies ,
            CasbinPolicySync::ROLES_MODEL             => $this->models[ 'roles'    ] ,
            CasbinPolicySync::SERVICES_MODEL          => $this->models[ 'services' ] ,
            CasbinPolicySync::USERS_MODEL             => $this->models[ 'users'    ] ,
            CasbinPolicySync::POLICY_HAS_PERMISSIONS  => $this->models[ 'policy_has_permissions'  ] ,
            CasbinPolicySync::ROLE_HAS_PERMISSIONS    => $this->models[ 'role_has_permissions'    ] ,
            CasbinPolicySync::ROLE_HAS_POLICIES       => $this->models[ 'role_has_policies'       ] ,
            CasbinPolicySync::SERVICE_HAS_PERMISSIONS => $this->models[ 'service_has_permissions' ] ,
            CasbinPolicySync::SERVICE_HAS_POLICIES    => $this->models[ 'service_has_policies'    ] ,
            CasbinPolicySync::USER_HAS_PERMISSIONS    => $this->models[ 'user_has_permissions'    ] ,
        ]) ;

        $sync->register( $this->models[ 'policy_has_permissions'  ] , EdgeSyncType::POLICY_PERMISSION  ) ;
        $sync->register( $this->models[ 'role_has_permissions'    ] , EdgeSyncType::ROLE_PERMISSION    ) ;
        $sync->register( $this->models[ 'role_has_policies'       ] , EdgeSyncType::ROLE_POLICY        ) ;
        $sync->register( $this->models[ 'service_has_permissions' ] , EdgeSyncType::SERVICE_PERMISSION ) ;
        $sync->register( $this->models[ 'service_has_policies'    ] , EdgeSyncType::SERVICE_POLICY     ) ;
        $sync->register( $this->models[ 'user_has_permissions'    ] , EdgeSyncType::USER_PERMISSION    ) ;
        $sync->register( $this->models[ 'user_has_roles'          ] , EdgeSyncType::USER_ROLE          ) ;

        $sync->registerPermissionDelete( $this->models[ 'permissions' ] ) ;
        $sync->registerRoleDelete      ( $this->models[ 'roles'       ] ) ;

        return $sync ;
    }
}
