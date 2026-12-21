<?php

declare(strict_types=1);

use Illuminate\Auth\Access\Gate;
use Illuminate\Auth\Access\Response as GateResponse;
use Illuminate\Auth\GenericUser;
use Illuminate\Config\Repository;
use Illuminate\Contracts\Auth\Access\Gate as GateContract;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Events\Dispatcher;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Filesystem\FilesystemServiceProvider;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Illuminate\Translation\TranslationServiceProvider;
use Skrynya\Laravel\BackupRestore\BackupServiceProvider;
use Skrynya\Laravel\BackupRestore\Http\BackupApiRoutes;
use Skrynya\Laravel\BackupRestore\Http\Contracts\CreateBackupArchive;
use Skrynya\Laravel\BackupRestore\Http\Contracts\RequestBackupRestore;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

beforeEach(function (): void {
    $this->app = new Application(dirname(__DIR__));
    $this->router = new Router(new Dispatcher($this->app), $this->app);
    $this->gate = new Gate($this->app, static fn () => null);
    $this->app->instance(GateContract::class, $this->gate);
    $this->app->instance('config', new Repository(['app' => ['locale' => 'en', 'fallback_locale' => 'en']]));
    $this->app->instance('router', $this->router);
    $this->app->register(FilesystemServiceProvider::class);
    $this->app->register(TranslationServiceProvider::class);
    $this->app->register(BackupServiceProvider::class);
    $this->app->boot();

    $this->dispatch = function (string $path, ?Authenticatable $actor, string $body = '') {
        $request = Request::create($path, 'POST', server: [
            'HTTP_ACCEPT' => 'application/json',
            'CONTENT_TYPE' => 'application/json',
        ], content: $body);
        $request->setUserResolver(static fn () => $actor);
        $this->app->instance('request', $request);

        return $this->router->dispatch($request);
    };
    $this->actor = new GenericUser(['id' => 17]);
    $this->archive = '44000000-0000-4000-8000-000000000001';
    $this->operation = '44000000-0000-4000-8000-000000000002';
});

it('registers no API routes through package discovery', function (): void {
    expect($this->router->getRoutes()->getRoutes())->toBe([]);
});

it('registers opt-in named POST routes and cacheable controller actions', function (): void {
    $this->router->prefix('api')->group(static function (Router $router): void {
        BackupApiRoutes::register($router);
    });
    $routes = $this->router->getRoutes();
    $routes->refreshNameLookups();
    foreach ([
        'backup-import.archives.store' => 'api/backup-import/archives',
        'backup-import.archives.restore' => 'api/backup-import/archives/{archiveId}/restore',
    ] as $name => $uri) {
        $route = $routes->getByName($name);
        expect($route->uri())->toBe($uri)
            ->and($route->methods())->toBe(['POST']);
        $route->prepareForSerialization();
    }
});

it('refuses guests and users without the relevant ability before resolving a handler', function (): void {
    BackupApiRoutes::register($this->router);
    foreach (['/backup-import/archives', "/backup-import/archives/{$this->archive}/restore"] as $path) {
        expect(($this->dispatch)($path, null)->getStatusCode())->toBe(401);
        expect(($this->dispatch)($path, $this->actor)->getStatusCode())->toBe(403);
    }
});

it('creates a backup through the configured handler without disclosing the storage path', function (): void {
    BackupApiRoutes::register($this->router);
    $this->gate->define(BackupApiRoutes::CREATE, fn ($actor) => $actor === $this->actor);
    $this->app->instance(CreateBackupArchive::class, new class($this->actor, $this->archive) implements CreateBackupArchive
    {
        public function __construct(private Authenticatable $expectedActor, private string $archive) {}

        public function create(Authenticatable $actor): string
        {
            expect($actor)->toBe($this->expectedActor);

            return $this->archive;
        }
    });
    $result = ($this->dispatch)('/backup-import/archives', $this->actor, '{}');
    expect($result->getStatusCode())->toBe(201)
        ->and($result->getData(true))->toBe(['archive_id' => $this->archive])
        ->and($result->headers->hasCacheControlDirective('no-store'))->toBeTrue();
    expect(($this->dispatch)("/backup-import/archives/{$this->archive}/restore", $this->actor)->getStatusCode())
        ->toBe(403);
});

it('authorizes a specific archive and delegates restore requests without returning completed status', function (): void {
    BackupApiRoutes::register($this->router);
    $this->gate->define(BackupApiRoutes::RESTORE, fn ($actor, $id) => $actor === $this->actor && $id === $this->archive);
    $this->app->instance(RequestBackupRestore::class, new class($this->actor, $this->archive, $this->operation) implements RequestBackupRestore
    {
        public function __construct(private Authenticatable $expectedActor, private string $archive, private string $operation) {}

        public function request(Authenticatable $actor, string $archiveId): string
        {
            expect($actor)->toBe($this->expectedActor)->and($archiveId)->toBe($this->archive);

            return $this->operation;
        }
    });
    $response = ($this->dispatch)("/backup-import/archives/{$this->archive}/restore", $this->actor);
    expect($response->getStatusCode())->toBe(202)
        ->and($response->getData(true))->toBe(['operation_id' => $this->operation])
        ->and($response->headers->hasCacheControlDirective('no-store'))->toBeTrue();
    expect(($this->dispatch)("/backup-import/archives/{$this->operation}/restore", $this->actor)->getStatusCode())
        ->toBe(403);
    expect(($this->dispatch)('/backup-import/archives', $this->actor)->getStatusCode())->toBe(403);
    expect(fn () => ($this->dispatch)('/backup-import/archives/not-a-uuid/restore', $this->actor))
        ->toThrow(NotFoundHttpException::class);
});

it('rejects request options and fails closed when a handler is not configured', function (): void {
    BackupApiRoutes::register($this->router);
    $this->gate->define(BackupApiRoutes::CREATE, static fn () => true);
    $this->gate->define(BackupApiRoutes::RESTORE, static fn () => true);
    foreach (['/backup-import/archives', "/backup-import/archives/{$this->archive}/restore"] as $path) {
        expect(($this->dispatch)($path, $this->actor)->getStatusCode())->toBe(501);
        expect(($this->dispatch)($path, $this->actor, '{"force":true}')->getStatusCode())->toBe(422);
        expect(($this->dispatch)($path, $this->actor, '{')->getStatusCode())->toBe(422);
        expect(($this->dispatch)($path.'?path=archive.zip', $this->actor)->getStatusCode())->toBe(422);
    }
});

it('never accepts a filesystem path as a successful archive identifier', function (): void {
    BackupApiRoutes::register($this->router);
    $this->gate->define(BackupApiRoutes::CREATE, static fn () => true);
    $this->app->instance(CreateBackupArchive::class, new class implements CreateBackupArchive
    {
        public function create(Authenticatable $actor): string
        {
            return '/private/synthetic.zip';
        }
    });

    expect(fn () => ($this->dispatch)('/backup-import/archives', $this->actor))
        ->toThrow(UnexpectedValueException::class, 'The backup API handler must return an opaque UUID.');
});

it('localizes controller errors without changing their machine-readable codes', function (): void {
    BackupApiRoutes::register($this->router);
    $create = '/backup-import/archives';
    $restore = "$create/{$this->archive}/restore";

    $this->app['translator']->setLocale('uk');
    $unauthorized = ($this->dispatch)($create, null);
    expect($unauthorized->getStatusCode())->toBe(401)
        ->and($unauthorized->getData(true))->toBe([
            'code' => 'authentication_required',
            'message' => 'Потрібно увійти в систему.',
        ])
        ->and($unauthorized->headers->hasCacheControlDirective('no-store'))->toBeTrue();

    expect(($this->dispatch)($create, $this->actor)->getData(true))->toBe([
        'code' => 'forbidden',
        'message' => 'У вас немає дозволу на цю операцію.',
    ]);
    $this->gate->define(BackupApiRoutes::RESTORE, static fn () => GateResponse::denyAsNotFound('Private implementation details.'));
    $denial = ($this->dispatch)($restore, $this->actor);
    expect($denial->getStatusCode())->toBe(404)
        ->and($denial->getData(true))->toBe([
            'code' => 'archive_not_found',
            'message' => 'Резервну копію не знайдено.',
        ]);

    $this->gate->define(BackupApiRoutes::CREATE, static fn () => true);
    $this->gate->define(BackupApiRoutes::RESTORE, static fn () => true);
    expect(($this->dispatch)($create, $this->actor, '{')->getData(true))->toBe([
        'code' => 'invalid_create_request', 'message' => 'Створення архіву не приймає додаткових параметрів.',
    ])->and(($this->dispatch)($restore, $this->actor, '{')->getData(true))->toBe([
        'code' => 'invalid_restore_request', 'message' => 'Відновлення з архіву не приймає додаткових параметрів.',
    ])->and(($this->dispatch)($create, $this->actor)->getData(true))->toBe([
        'code' => 'create_not_configured', 'message' => 'Створення архівів не налаштовано.',
    ])->and(($this->dispatch)($restore, $this->actor)->getData(true))->toBe([
        'code' => 'restore_not_configured', 'message' => 'Відновлення з архіву не налаштовано.',
    ]);

    $this->app['translator']->setLocale('en');
    expect(($this->dispatch)($create, null)->getData(true))->toBe([
        'code' => 'authentication_required', 'message' => 'Authentication required.',
    ]);

    $this->app['translator']->setFallback('pl');
    $this->app['translator']->setLocale('fr');
    expect(($this->dispatch)($restore, null)->getData(true))->toBe([
        'code' => 'authentication_required', 'message' => 'Authentication required.',
    ]);
});

it('ships the same API error keys in English and Ukrainian', function (): void {
    $en = require __DIR__.'/../lang/en/api.php';
    $uk = require __DIR__.'/../lang/uk/api.php';

    expect(array_keys($en))->toBe(array_keys($uk));
});

it('allows the application to override the package translation', function (): void {
    BackupApiRoutes::register($this->router);
    $files = new Filesystem;
    $lang = __DIR__.'/locale-'.bin2hex(random_bytes(8));
    $path = $lang.'/vendor/backup-import/uk';
    $files->makeDirectory($path, 0700, true);

    try {
        $files->put($path.'/api.php', "<?php return ['authentication_required' => 'Увійдіть у свій акаунт.'];");
        $this->app->useLangPath($lang);
        $this->app['translator']->setLocale('uk');

        expect(($this->dispatch)('/backup-import/archives', null)->getData(true))->toBe([
            'code' => 'authentication_required',
            'message' => 'Увійдіть у свій акаунт.',
        ]);
    } finally {
        $files->deleteDirectory($lang);
    }
});
