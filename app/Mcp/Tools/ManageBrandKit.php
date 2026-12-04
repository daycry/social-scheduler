<?php

namespace App\Mcp\Tools;

use App\Mcp\Abilities;
use App\Models\User;
use App\Services\Studio\StudioService;
use App\Support\PublicId;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;

#[Name('manage_brand_kit')]
#[Description('Consulta el kit de la marca omitiendo kit. Envía solo los campos que quieras cambiar. Alinea font_ids con fonts, usando null para familias sin cara privada. logos usa UUID de recursos registrados. Requiere designs:write. get_design incluye el kit con designs:read.')]
class ManageBrandKit extends SchedulerTool
{
    protected function ability(): string
    {
        return Abilities::DESIGNS_WRITE;
    }

    protected function resource(): ?string
    {
        return 'brand';
    }

    public function schema(JsonSchema $schema): array
    {
        return $this->brandSchema($schema) + ['kit' => $schema->object(['palette' => $schema->array()->items($schema->string()),
            'fonts' => $schema->array()->items($schema->string()), 'font_ids' => $schema->array()->items($schema->string()->format(PublicId::FORMAT)->nullable())->description('UUID de los recursos'), 'logos' => $schema->array()->items($schema->string()->format(PublicId::FORMAT))->description('UUID de los recursos'),
            'guidelines' => $schema->string(), 'voice' => $schema->string(),
            'watermark' => $schema->object(['enabled' => $schema->boolean(), 'logo_id' => $schema->string()->format(PublicId::FORMAT)->nullable()->description('UUID del logotipo. ID incluido en logos.'),
                'position' => $schema->string(), 'opacity' => $schema->integer()->description('Porcentaje de 5 a 100.'),
                'size' => $schema->integer()->description('De 5 a 50 por ciento del ancho.'),
                'margin' => $schema->integer()->description('De 0 a 20 por ciento.')])])];
    }

    protected function run(Request $request, User $user): array
    {
        $brand = $this->brandFrom($request, $user);
        $data = $request->validate(['kit' => ['sometimes', 'array']]);
        $studio = app(StudioService::class);

        return array_key_exists('kit', $data) ? $studio->updateKit($user, $brand, $data['kit']) : $studio->kit($user, $brand);
    }
}
