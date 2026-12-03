<?php

namespace App\Mcp\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;

trait StudioPayload
{
    protected function studioGeometryDescription(): string
    {
        return ' Los x/y de cada hijo de group son relativos a la esquina superior izquierda de la caja de su grupo inmediato, que incluye strokeWidth. Se recomienda strokeWidth: 0 en grupos, que no pintan borde. mask en image/video/rect/ellipse/triangle/path admite ellipse, rounded_rect (radius), path (d SVG local, hasta 20000 caracteres, comandos M L H V C S Q T A Z, operandos de -32000 a 32000 y radios de arco de 0 a 32000), star (points 3–12, innerRadius 0.2–0.9), polygon (sides 3–12) y heart. perspective en image/text/rect es {rotateX, rotateY} en grados, ambos entre -60 y 60.';
    }

    protected function designPayloadSchema(JsonSchema $schema, bool $dimensionsRequired = true, bool $documentRequired = true): array
    {
        return [
            'name' => $schema->string()->description('Nombre del diseño, hasta 255 caracteres')->required(),
            'document' => $schema->object([
                'schema_version' => $schema->integer()->enum([1])->required(),
                'width' => $schema->integer()->min(40)->max(8000)->required($dimensionsRequired),
                'height' => $schema->integer()->min(40)->max(8000)->required($dimensionsRequired),
                'pages' => $schema->array()->items($schema->object([
                    'id' => $schema->string()->required(), 'name' => $schema->string(),
                    'background' => $schema->anyOf([$schema->string(), $schema->object()])->required(),
                    'duration' => $schema->number(),
                    'elements' => $schema->array()->items($schema->object())->required(),
                ]))->required(),
            ])->description('Documento nativo v1, nunca JSON Fabric. 1–100 páginas, 500 elementos/página, 2 MiB. Elementos text/rect/ellipse/triangle/line/path/image/video/group con id único, x,y,width,height; grupos elements con x/y relativos a su esquina superior izquierda; imágenes/vídeos asset_id registrado de la misma marca, nunca URL/src. Texto plano; fill/background hexadecimal o gradiente linear o radial; shadow objeto o lista de hasta 4. get_design devuelve documento y recursos para editar conservando sus propiedades.')->required($documentRequired),
            'folder_id' => $schema->integer()->nullable()->description('Solo al crear: carpeta de la misma marca. Actualizar ignora este campo; para cambiar la carpeta usa manage_design_folder (move)'),
            'is_template' => $schema->boolean()->description('Guardar como plantilla reutilizable'),
        ];
    }
}
