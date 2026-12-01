<?php declare(strict_types=1);

namespace Budgetcontrol\jobs\Tests\Commands;

use Carbon\Carbon;
use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Facade;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use ReflectionProperty;

abstract class InMemoryDatabaseTestCase extends TestCase
{
    protected Capsule $db;
    private ReflectionProperty $capsuleInstance;
    private ?Capsule $previousCapsule;
    private ?ConnectionResolverInterface $previousResolver;
    private mixed $previousDispatcher;
    private mixed $previousFacadeApplication;
    private mixed $previousTestNow;
    private ?string $previousAppKey;

    protected function setUp(): void
    {
        parent::setUp();
        $this->capsuleInstance = new ReflectionProperty(Capsule::class, 'instance');
        $this->previousCapsule = $this->capsuleInstance->getValue();
        $this->previousResolver = Model::getConnectionResolver();
        $this->previousDispatcher = Model::getEventDispatcher();
        $this->previousFacadeApplication = Facade::getFacadeApplication();
        $this->previousTestNow = Carbon::getTestNow();
        $this->previousAppKey = $_ENV['APP_KEY'] ?? null;

        $_ENV['APP_KEY'] = 'base64:' . base64_encode(str_repeat('k', 32));
        $container = new Container();
        $container->instance('log', new NullLogger());
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($container);

        $this->db = new Capsule();
        $this->db->addConnection(['driver' => 'sqlite', 'database' => ':memory:']);
        $this->db->setAsGlobal();
        Model::unsetEventDispatcher();
        $this->db->bootEloquent();
    }

    protected function tearDown(): void
    {
        try {
            $this->db->getConnection()->disconnect();
        } finally {
            $this->capsuleInstance->setValue(null, $this->previousCapsule);
            if ($this->previousResolver === null) {
                Model::unsetConnectionResolver();
            } else {
                Model::setConnectionResolver($this->previousResolver);
            }
            if ($this->previousDispatcher === null) {
                Model::unsetEventDispatcher();
            } else {
                Model::setEventDispatcher($this->previousDispatcher);
            }
            Facade::clearResolvedInstances();
            Facade::setFacadeApplication($this->previousFacadeApplication);
            Carbon::setTestNow($this->previousTestNow);
            if ($this->previousAppKey === null) {
                unset($_ENV['APP_KEY']);
            } else {
                $_ENV['APP_KEY'] = $this->previousAppKey;
            }
            parent::tearDown();
        }
    }
}
