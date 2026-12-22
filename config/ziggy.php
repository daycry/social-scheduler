<?php

/**
 * Rutas que se escriben en el HTML para `route()` en el navegador. `ZiggyRoutesTest` falla si el frontend usa una que no está.
 */
return [
    'except' => [
        // API, MCP y su OAuth: sus clientes no son la interfaz. La pantalla de consentimiento sí usa `mcp.oauth.authorize.decide`.
        'api.*', 'sanctum.*', 'mcp.oauth.authorization-server*', 'mcp.oauth.protected-resource*', 'mcp.oauth.authorize',
        'mcp.oauth.register', 'mcp.oauth.token',
        // Vueltas de otros servicios e infraestructura.
        '*.callback', 'canva.return', 'health', 'security.*', 'storage.*',
        // Páginas y formularios públicos que no son de Inertia, y enlaces que viajan por correo.
        'calendar.feed', 'legal.*', 'shortlinks.go', 'sites.public*', 'sites.contact', 'sites.media', 'sites.unlock', 'sites.vote',
        'smartlinks.go', 'smartlinks.public', 'smartlinks.subscribe', '*.unsubscribe*', 'verification.verify',
        // Ficheros: el servidor entrega su dirección ya hecha, casi siempre firmada.
        'brands.avatar', 'media.download', 'media.thumbnail', 'media.upload', 'profile.export.download', 'profile.export.link',
        'reports.download', 'reports.link', 'sites.preview-media', 'studio.assets.file', 'studio.assets.thumbnail',
        'studio.designs.thumbnail', 'studio.exports.download', 'studio.link.asset', 'studio.link.font', 'studio.shared.asset', 'studio.shared.font',
        'studio.shared.thumbnail',
    ],

    'groups' => [
        // Sin sesión: acceso, registro, portada y revisión de un diseño por enlace.
        'guest' => [
            'dashboard', 'login', 'register', 'password.request', 'password.email', 'password.store', 'profile.theme', 'social.redirect',
            'two-factor.challenge.store', 'studio.link.comments.*',
        ],
    ],
];
