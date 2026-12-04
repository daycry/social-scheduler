<?php

namespace App\Mcp\Tools;

use App\Services\Studio\StudioDocument;
use App\Support\PublicId;
use Illuminate\Contracts\JsonSchema\JsonSchema;

trait StudioPayload
{
    protected function studioDocumentDescription(): string
    {
        return ' El ángulo (angle) del degradado lineal usa grados matemáticos en el lienzo: 0 = izquierda a derecha, 90 = arriba abajo, 180 = derecha a izquierda, 270 = abajo arriba. En CSS, 180deg va de arriba abajo. En un group, x/y de cada hijo parten de la esquina superior izquierda de la caja del grupo inmediato, incluido strokeWidth (se recomienda 0). mask en image/video/rect/ellipse/triangle/path admite ellipse, rounded_rect (radius), path (d SVG local), star (points, innerRadius), polygon (sides) y heart. perspective en image/text/rect usa {rotateX, rotateY} de −60 a 60 grados. fontWeight es entero de 100-900 en pasos de 100 (400 por defecto). font_id fija el UUID de la cara privada.';
    }

    protected function designPayloadSchema(JsonSchema $schema, bool $dimensionsRequired = true, bool $documentRequired = true): array
    {
        return [
            'name' => $schema->string()->description('Nombre del diseño, hasta 255 caracteres')->required(),
            'document' => $schema->object([
                'schema_version' => $schema->integer()->enum([1, 2])->required(),
                'width' => $schema->integer()->min(40)->max(8000)->required($dimensionsRequired),
                'height' => $schema->integer()->min(40)->max(8000)->required($dimensionsRequired),
                'timeline' => $schema->object([
                    'fps' => $schema->integer()->required(),
                    'audio_tracks' => $schema->array()->items($schema->object(['asset_id' => $schema->string()->format(PublicId::FORMAT)->description('UUID del recurso de audio')->required()]))->required(),
                    'captions' => $schema->object(['style' => $schema->object(['font_id' => $schema->string()->format(PublicId::FORMAT)->description('UUID de la fuente')])]),
                ])->description('Obligatoria en v2. Conserva las pistas y los subtítulos existentes al editar.'),
                'pages' => $schema->array()->items($schema->object([
                    'id' => $schema->string()->required(), 'name' => $schema->string(),
                    'background' => $schema->anyOf([$schema->string(), $schema->object()])->required(),
                    'duration' => $schema->number(),
                    'transition' => $schema->object()->description('Solo v2. Transición {type, duration} a la página siguiente.'),
                    'elements' => $schema->array()->items($schema->object([
                        'asset_id' => $schema->string()->format(PublicId::FORMAT)->description('UUID del recurso de imagen o vídeo'),
                        'font_id' => $schema->string()->format(PublicId::FORMAT)->nullable()->description('UUID de la fuente'),
                        'chart' => $schema->object([
                            'binding' => $schema->object(['dataset' => $schema->object(['id' => $schema->string()->format(PublicId::FORMAT)->description('UUID del dataset')])]),
                            'style' => $schema->object(['font_id' => $schema->string()->format(PublicId::FORMAT)->description('UUID de la fuente')]),
                        ]),
                    ]))->required(),
                ]))->required(),
            ])->description('JSON nativo. Hasta 2 MiB, 100 páginas y 500 elementos por página. Elementos con id único, x, y, width y height. Tipos: '.implode(', ', StudioDocument::TYPES).'. group contiene elements. Imagen y vídeo usan asset_id registrado en la marca. rect redondea con radius. fill/background admiten hex o {type: linear, angle, stops} / {type: radial, cx, cy, r, stops}. stops contiene {offset, color}. shadow es {color, blur, offsetX, offsetY} o una lista de hasta 4.')->required($documentRequired),
            'folder_id' => $schema->string()->format(PublicId::FORMAT)->nullable()->description('UUID de la carpeta. Solo al crear: carpeta de la misma marca. Actualizar ignora este campo; para cambiar la carpeta usa manage_design_folder (move)'),
            'is_template' => $schema->boolean()->description('Guardar como plantilla reutilizable'),
        ];
    }
}
