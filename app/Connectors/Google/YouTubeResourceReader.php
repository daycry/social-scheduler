<?php

namespace App\Connectors\Google;

use App\Connectors\Exceptions\QuotaExceededException;
use App\Models\SocialAccount;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use UnexpectedValueException;

/** Listas de recursos retenidos. Un 404 ambiguo pide dividir el lote; una lista vacía confirma la ausencia. */
final class YouTubeResourceReader
{
    public function __construct(private YouTubeClient $client, private YouTubeInboxBudget $inbox) {}

    public function fetch(SocialAccount $account, string $resource, Collection $rows): ?Collection
    {
        $ids = $rows->pluck('external_id')->filter()->unique()->values();
        if ($ids->isEmpty()) {
            return collect();
        }
        $this->reserveUnit($resource);
        $query = $resource === 'channels' ? ['mine' => 'true', 'maxResults' => 50] : ['id' => $ids->implode(',')];
        if ($resource === 'comments') {
            $query['textFormat'] = 'plainText';
        }
        $query['part'] = $resource === 'videos' ? 'snippet,status' : 'snippet';
        $http = $this->client->send($account, fn ($http) => $http->get(YouTubeClient::API.'/'.$resource, $query), false);
        if ($http->status() === 404 && in_array($http->json('error.errors.0.reason'), ['commentNotFound', 'videoNotFound'], true)) {
            return $rows->count() > 1 ? null : collect();
        }
        if (! $http->successful()) {
            throw $this->client->exceptionFor($http);
        }
        $response = $http->json();
        if (! is_array($response['items'] ?? null) || ! empty($response['nextPageToken'])) {
            throw new UnexpectedValueException('Lista de YouTube incompleta.');
        }

        foreach ($response['items'] as $item) {
            if ($resource === 'videos' && ($item['status']['uploadStatus'] ?? null) === 'deleted' && is_string($item['id'] ?? null)) {
                continue;
            }
            if (! is_string($item['id'] ?? null) || ! is_array($item['snippet'] ?? null)
                || ($resource === 'videos' && ! is_string($item['snippet']['channelId'] ?? null))) {
                throw new UnexpectedValueException('Recurso de YouTube incompleto.');
            }
        }

        return collect($response['items'])->keyBy('id');
    }

    private function reserveUnit(string $resource): void
    {
        // Los workers de metrics reservan antes del HTTP, también si la respuesta acaba en error.
        Cache::lock('youtube:retention:reserve', 5)->block(2, function () use ($resource) {
            $this->client->quota()->assertAvailable(1);
            $reset = $this->client->quota()->resetsAt();
            $key = 'youtube:retention:'.now('America/Los_Angeles')->toDateString();
            if ((int) Cache::get($key, 0) >= (int) config('social.youtube.retention_daily_units')) {
                throw new QuotaExceededException('Presupuesto diario de verificación de YouTube agotado.', $reset);
            }
            if ($resource === 'comments') {
                $this->inbox->assertAllows(1);
                $this->inbox->charge(1);
            }
            Cache::add($key, 0, $reset->addDay());
            Cache::increment($key);
            $this->client->quota()->charge(1);
        });
    }
}
