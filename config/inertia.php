<?php

return [

    // Solo lo que difiere del paquete, que completa el resto. La carpeta es `Pages`: con minúscula no se encuentra en Linux.
    'pages' => [
        'ensure_pages_exist' => false,
        'paths' => [resource_path('js/Pages')],
        'extensions' => ['vue'],
    ],

    // Sin renderizado en servidor: la aplicación no compila ese paquete.
    'ssr' => ['enabled' => false],

    // Guardaría en disco las peticiones con sus datos: apagadas también en local.
    'devtools' => ['enabled' => false],

];
