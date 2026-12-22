<?php

namespace App\Connectors;

/**
 * Catalogo de redes soportadas. Es la fuente unica de etiqueta, color, proveedor y forma de conexion:
 * el shell de Inertia, las rutas, la IA y las descripciones del MCP leen de aqui. Los mapas de datos
 * por red (reglas de media, metricas, presets) se quedan en su sitio y los protege NetworkCoverageTest.
 *
 * Instagram y Facebook comparten proveedor OAuth (Meta).
 */
enum Network: string
{
    case Instagram = 'instagram';
    case Facebook = 'facebook';
    case YouTube = 'youtube';
    case TikTok = 'tiktok';
    case Bluesky = 'bluesky';
    case Threads = 'threads';
    case LinkedIn = 'linkedin';
    case Pinterest = 'pinterest';
    case Mastodon = 'mastodon';
    case Telegram = 'telegram';

    /** Conexion por redireccion OAuth. */
    public const AUTH_OAUTH = 'oauth';

    /** Conexion con credenciales escritas por el usuario (Bluesky: handle + app password; Mastodon: instancia + token; Telegram: token del bot + canal). */
    public const AUTH_CREDENTIALS = 'credentials';

    public function provider(): string
    {
        return match ($this) {
            self::Instagram, self::Facebook => 'meta',
            self::YouTube => 'google',
            self::TikTok => 'tiktok',
            self::Bluesky => 'bluesky',
            self::Threads => 'threads',
            self::LinkedIn => 'linkedin',
            self::Pinterest => 'pinterest',
            self::Mastodon => 'mastodon',
            self::Telegram => 'telegram',
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::Instagram => 'Instagram',
            self::Facebook => 'Facebook',
            self::YouTube => 'YouTube',
            self::TikTok => 'TikTok',
            self::Bluesky => 'Bluesky',
            self::Threads => 'Threads',
            self::LinkedIn => 'LinkedIn',
            self::Pinterest => 'Pinterest',
            self::Mastodon => 'Mastodon',
            self::Telegram => 'Telegram',
        };
    }

    /** Nombre corto para pestanas y filtros estrechos. */
    public function shortLabel(): string
    {
        return match ($this) {
            self::Instagram => 'IG',
            self::Facebook => 'FB',
            self::YouTube => 'YT',
            self::TikTok => 'TT',
            self::Bluesky => 'BS',
            self::Threads => 'TH',
            self::LinkedIn => 'LI',
            self::Pinterest => 'PI',
            self::Mastodon => 'MA',
            self::Telegram => 'TG',
        };
    }

    /** Color de marca de la red (hex). */
    public function color(): string
    {
        return match ($this) {
            self::Instagram => '#db2777',
            self::Facebook => '#2563eb',
            self::YouTube => '#dc2626',
            self::TikTok => '#111827',
            self::Bluesky => '#0a7aff',
            self::Threads => '#000000',
            self::LinkedIn => '#0a66c2',
            self::Pinterest => '#e60023',
            self::Mastodon => '#6364ff',
            self::Telegram => '#229ed9',
        };
    }

    /** Como se conecta: `oauth` (redireccion) o `credentials` (formulario). */
    public function authKind(): string
    {
        return match ($this) {
            self::Bluesky, self::Mastodon, self::Telegram => self::AUTH_CREDENTIALS,
            default => self::AUTH_OAUTH,
        };
    }

    /** @return list<string> Proveedores de todas las redes del catalogo. */
    public static function providers(): array
    {
        return array_values(array_unique(array_map(fn (self $n) => $n->provider(), self::cases())));
    }

    /**
     * Redes que esta instalacion puede ofrecer: las que tienen conector registrado (p. ej. Threads
     * desaparece si falta su app de Meta).
     *
     * @return list<self>
     */
    public static function offered(): array
    {
        $registry = app(ConnectorRegistry::class);

        return array_values(array_filter(self::cases(), fn (self $n) => $registry->has($n->provider())));
    }

    /**
     * ¿Se puede usar esta red en esta instalacion? Bluesky, Mastodon y Telegram se apagan con `BLUESKY_ENABLED=false`, `MASTODON_ENABLED=false` y `TELEGRAM_ENABLED=false`, y Threads con `THREADS_ENABLED=false` o
     * sin `THREADS_APP_ID` (red no configurada): sus cuentas siguen conectadas, pero no se pueden elegir en el compositor, ni reprogramar,
     * ni usar desde el MCP, y la red no sale en Conexiones ni en los filtros.
     */
    public function isAvailable(): bool
    {
        return match ($this) {
            self::Bluesky => (bool) config('social.bluesky.enabled', true),
            self::Threads => (bool) config('social.threads.enabled', true) && (string) config('services.threads.client_id') !== '',
            // LinkedIn y Pinterest (T-18): sin las credenciales de su app (config/env, vacias por defecto) la red sale «no configurada».
            self::LinkedIn => (bool) config('social.linkedin.enabled', true) && (string) config('services.linkedin.client_id') !== '',
            self::Pinterest => (bool) config('social.pinterest.enabled', true) && (string) config('services.pinterest.client_id') !== '',
            self::Mastodon => (bool) config('social.mastodon.enabled', true),
            self::Telegram => (bool) config('social.telegram.enabled', true),
            default => true,
        };
    }

    /**
     * ¿Solo se gestiona desde la web? Sus datos no salen por el MCP, la API, los webhooks ni la IA, y desde ahí tampoco se actúa sobre ella.
     * Es la única regla: quien la aplica pregunta aquí o a `App\Enums\Audience`.
     */
    public function isWebOnly(): bool
    {
        return $this === self::YouTube;
    }

    /**
     * ¿Sus cifras van siempre solas? Las políticas de la API de YouTube no permiten combinarlas con las de otras redes ni sumar canales:
     * quedan fuera de todo total que mezcle cuentas y se enseñan canal a canal (`AnalyticsService::channels()`), sin puestos.
     */
    public function standsAlone(): bool
    {
        return $this === self::YouTube;
    }

    /** @return list<string> Valores de las redes que no entran en ningún total, para excluirlas en una consulta. */
    public static function standaloneValues(): array
    {
        return array_values(array_map(fn (self $n) => $n->value, array_filter(self::cases(), fn (self $n) => $n->standsAlone())));
    }

    /**
     * Nombre de un total que suma varias redes: «Todas» o, si alguna de `$apart` queda fuera, «Todas salvo YouTube».
     *
     * @param  iterable<string>  $apart  redes con cifras aparte presentes
     */
    public static function totalLabel(iterable $apart): string
    {
        $labels = collect($apart)->unique()->map(fn (string $n) => self::from($n)->label())->implode(', ');

        return $labels === '' ? 'Todas' : "Todas salvo {$labels}";
    }

    /** Aviso obligatorio junto a las cifras de la red que calcula la aplicación (`null` si la red no lo exige). */
    public function metricsNotice(): ?string
    {
        return $this->standsAlone()
            ? "Las interacciones, las tasas, las medias, las variaciones y las sumas del periodo están calculadas por Social Scheduler con datos de {$this->label()}. No son cifras de {$this->label()}."
            : null;
    }

    /** @return list<string> Valores de las redes disponibles en esta instalacion que admiten los clientes externos (para los esquemas MCP). */
    public static function externalValues(): array
    {
        return array_values(array_map(fn (self $n) => $n->value, array_filter(self::cases(), fn (self $n) => $n->isAvailable() && ! $n->isWebOnly())));
    }

    /** Descripcion para el MCP: «instagram, facebook o tiktok» (las mismas redes que `externalValues()`). */
    public static function externalListing(): string
    {
        $values = self::externalValues();
        $last = array_pop($values);

        return $values ? implode(', ', $values).' o '.$last : $last;
    }

    /**
     * Datos publicos del catalogo para el navegador.
     *
     * @return array{value: string, label: string, short_label: string, color: string, provider: string, auth_kind: string}
     */
    public function toArray(): array
    {
        return [
            'value' => $this->value,
            'label' => $this->label(),
            'short_label' => $this->shortLabel(),
            'color' => $this->color(),
            'provider' => $this->provider(),
            'auth_kind' => $this->authKind(),
        ];
    }
}
