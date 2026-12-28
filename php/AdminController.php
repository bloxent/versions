<?php

declare(strict_types=1);

namespace Versions;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Pterodactyl\Facades\Activity;
use Throwable;

/** The software of the owner. The panel lets only administrators come here. */
final class AdminController
{
    public function all(): JsonResponse
    {
        return new JsonResponse(['own' => Own::query()->orderBy('name')->get()->map(self::shown(...)), 'most' => Own::MOST]);
    }

    public function save(Request $request, Sources $sources, ?int $own = null): JsonResponse
    {
        $want = $request->validate([
            'name' => ['required', 'string', 'max:40', 'regex:/^[^\p{C}<>]+$/u', Rule::unique('versions_own', 'name')->ignore($own), Rule::notIn(array_column(Software::options(), 'label'))],
            'kind' => ['required', 'in:game,proxy'],
            'loads' => ['present', 'array', 'list', 'max:2'],
            'loads.*' => ['in:plugins,mods', 'distinct'],
            'eula' => ['required', 'boolean'],
            'offered' => ['required', 'boolean'],
            'versions' => ['required', 'array', 'list', 'min:1', 'max:'.Own::MOST],
            'versions.*.id' => ['required', 'string', 'distinct:ignore_case', 'regex:/^[A-Za-z0-9][\w.+-]{0,59}$/D'],
            'versions.*.url' => ['required', 'string', 'max:1000', fn (string $key, mixed $value, callable $fail) => Own::isAddress((string) $value) || $fail(__('ext-versions::ui.own.bad_url'))],
            'versions.*.sum' => ['required', 'string', 'regex:/^[0-9a-f]{64}$/iD'],
            'versions.*.java' => ['required', 'integer', 'between:8,99'],
            'versions.*.early' => ['required', 'boolean'],
        ]);
        $want['versions'] = array_map(fn (array $one): array => ['id' => $one['id'], 'url' => $one['url'], 'sum' => strtolower($one['sum']), 'java' => (int) $one['java'], 'early' => (bool) $one['early']], $want['versions']);
        $row = $own === null ? new Own : Own::query()->findOrFail($own);
        $known = array_column($row->versions ?? [], 'url');
        // Only new addresses are asked, once and at most a few: a typing error is better said here than in the middle of a change.
        foreach (array_slice(array_filter($want['versions'], fn (array $one): bool => ! in_array($one['url'], $known, true)), 0, 5, true) as $at => $one) {
            try {
                $sources->locate($one['url'], true);
            } catch (Throwable $problem) {
                throw ValidationException::withMessages(["versions.$at.url" => __('ext-versions::ui.own.no_file')]);
            }
        }
        $row->fill($want)->save();
        Activity::event('admin:versions.own')->property(['name' => $row->name])->log();

        return new JsonResponse(self::shown($row));
    }

    public function delete(int $own): JsonResponse
    {
        $row = Own::query()->findOrFail($own);
        $row->delete();
        Activity::event('admin:versions.own-gone')->property(['name' => $row->name])->log();

        return new JsonResponse(null, 204);
    }

    /** @return array<string, mixed> */
    private static function shown(Own $own): array
    {
        return $own->only(['id', 'name', 'kind', 'loads', 'eula', 'offered', 'versions']);
    }
}
