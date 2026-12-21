<?php

declare(strict_types=1);

namespace Skrynya\Laravel\BackupRestore\Http\Controllers;

use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Translation\Translator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Skrynya\Laravel\BackupRestore\Http\BackupApiRoutes;
use Skrynya\Laravel\BackupRestore\Http\Contracts\CreateBackupArchive;
use Skrynya\Laravel\BackupRestore\Http\Contracts\RequestBackupRestore;
use UnexpectedValueException;

final class BackupArchiveController
{
    public function __construct(
        private readonly Gate $gate,
        private readonly Container $container,
        private readonly Translator $translator,
    ) {}

    public function store(Request $request): JsonResponse
    {
        $actor = $request->user();
        if (! $actor instanceof Authenticatable) {
            return $this->error('authentication_required', 401);
        }

        if ($denial = $this->denial($actor, BackupApiRoutes::CREATE)) {
            return $denial;
        }
        if (! $this->isEmptyRequest($request)) {
            return $this->error('invalid_create_request', 422);
        }

        if (! $this->container->bound(CreateBackupArchive::class)) {
            return $this->error('create_not_configured', 501);
        }

        $id = $this->container->make(CreateBackupArchive::class)->create($actor);

        return $this->operation('archive_id', $id, 201);
    }

    public function restore(Request $request, string $archiveId): JsonResponse
    {
        $actor = $request->user();
        if (! $actor instanceof Authenticatable) {
            return $this->error('authentication_required', 401);
        }

        if ($denial = $this->denial($actor, BackupApiRoutes::RESTORE, [$archiveId])) {
            return $denial;
        }
        if (! $this->isEmptyRequest($request)) {
            return $this->error('invalid_restore_request', 422);
        }

        if (! $this->container->bound(RequestBackupRestore::class)) {
            return $this->error('restore_not_configured', 501);
        }

        $id = $this->container->make(RequestBackupRestore::class)->request($actor, $archiveId);

        return $this->operation('operation_id', $id, 202);
    }

    /** @param list<string> $arguments */
    private function denial(Authenticatable $actor, string $ability, array $arguments = []): ?JsonResponse
    {
        $decision = $this->gate->forUser($actor)->inspect($ability, $arguments);
        if ($decision->allowed()) {
            return null;
        }

        $status = $decision->status() ?? 403;
        $code = match ($status) {
            401 => 'authentication_required',
            404 => 'archive_not_found',
            default => 'forbidden',
        };

        return $this->error($code, $status);
    }

    private function error(string $code, int $status): JsonResponse
    {
        $key = 'backup-import::api.'.$code;
        $message = $this->translator->get($key);
        if (! is_string($message) || $message === $key) {
            $message = $this->translator->get($key, [], 'en');
        }

        return $this->response(['code' => $code, 'message' => is_string($message) && $message !== $key ? $message : $code], $status);
    }

    private function isEmptyRequest(Request $request): bool
    {
        if ($request->all() !== []) {
            return false;
        }

        $body = $request->getContent();

        return $body === '' || ($request->isJson() && preg_match('/\A[ \t\r\n]*\{[ \t\r\n]*\}[ \t\r\n]*\z/', $body) === 1);
    }

    private function operation(string $field, string $id, int $status): JsonResponse
    {
        if (! Str::isUuid($id)) {
            throw new UnexpectedValueException('The backup API handler must return an opaque UUID.');
        }

        return $this->response([$field => $id], $status);
    }

    /** @param array<string,string> $data */
    private function response(array $data, int $status): JsonResponse
    {
        return new JsonResponse($data, $status, ['Cache-Control' => 'no-store, private']);
    }
}
