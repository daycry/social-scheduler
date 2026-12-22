<?php

namespace App\Mcp\Tools;

use App\Mcp\Abilities;
use App\Models\User;
use App\Services\AccountPresenter;
use App\Services\SocialAccountService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('list_accounts')]
#[Description('Lista las cuentas conectadas de una marca y los tipos de contenido (content_type) que admite cada una. Nunca expone tokens de las redes. web_only_networks aparece si la marca tiene además cuentas que solo se gestionan desde la web.')]
#[IsReadOnly]
class ListAccounts extends SchedulerTool
{
    protected function ability(): string
    {
        return Abilities::BRANDS_READ;
    }

    protected function resource(): ?string
    {
        return 'brand';
    }

    public function schema(JsonSchema $schema): array
    {
        return $this->brandSchema($schema, 'Marca (obligatoria)');
    }

    protected function run(Request $request, User $user): array
    {
        $brand = $this->brandFrom($request, $user);

        return ['brand_id' => $brand->uuid, 'brand_name' => $brand->name] + app(AccountPresenter::class)->listing(app(SocialAccountService::class)->listForBrand($user, $brand));
    }
}
