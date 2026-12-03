<?php

namespace App\Services\Studio;

class StudioFontLibrary
{
    public function description(): string
    {
        $catalog = json_decode(file_get_contents(resource_path('js/Studio/font-library.json')), true, flags: JSON_THROW_ON_ERROR);
        $faces = array_map(fn (array $font): string => $font['family'].' ('.implode('–', $font['weights']).')', $catalog);

        return ' Familias disponibles sin subir archivos: Arial, '.implode(', ', $faces).'. Si existe una cara privada activa de la misma familia, tiene prioridad. Las familias variables usan el peso solicitado dentro de su rango. Las estáticas usan la cara disponible y permiten negrita sintética.';
    }
}
