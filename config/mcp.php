<?php

/*
| Se combina con la configuración de laravel/mcp (mergeConfigFrom): solo se definen aquí las claves propias.
| `allowed_origins` lo leen el middleware ValidateOrigin de laravel/mcp y McpGuard. Orígenes, además de
| APP_URL, que pueden llamar al MCP desde un navegador; sin cabecera Origin siempre se permite.
*/

return [
    'allowed_origins' => array_values(array_filter(array_map('trim', explode(',', (string) env('MCP_ALLOWED_ORIGINS', ''))))),
];
