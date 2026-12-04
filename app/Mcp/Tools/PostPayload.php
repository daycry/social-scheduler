<?php

namespace App\Mcp\Tools;

use App\Http\Requests\PostRequest;
use App\Support\PublicId;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;

/** Esquema y validacion compartidos por create_post/update_post (las mismas reglas que el compositor web). */
trait PostPayload
{
    /** @return array<string, mixed> */
    protected function payloadSchema(JsonSchema $schema): array
    {
        return [
            'text' => $schema->string()->description('Texto de la publicacion (la plantilla: lo publican los destinos que no tienen texto propio)'),
            'notes' => $schema->string()->description('Notas internas (texto plano, hasta 5000 caracteres). No se publican. Omitidas = no se tocan; vacias = se borran. Para un post ya publicado usa update_post_notes'),
            'campaign_id' => $schema->string()->format(PublicId::FORMAT)->nullable()->description('UUID de la campaña (list_campaigns); debe ser de la misma marca y no estar archivada. Omitido = no se toca; null = se quita la campana. Para un post ya publicado usa update_post_campaign'),
            'scheduled_at' => $schema->string()->description('Fecha/hora YYYY-MM-DD HH:MM; sin zona = zona horaria de la marca. Debe ser futura si schedule=true'),
            'schedule' => $schema->boolean()->description('true = programar; false = guardar como borrador')->required(),
            'publish_now' => $schema->boolean()->description('true = publicar ahora (sin fecha: la pone el servidor; no se puede combinar con scheduled_at). Equivale a programar y encolar de inmediato'),
            'requires_approval' => $schema->boolean()->description('true = el post nace como borrador pendiente de aprobacion y no se programa ni publica hasta que lo apruebe el propietario o un aprobador de la marca (approve_post / reject_post)'),
            'media_ids' => $schema->array()->items($schema->string()->format(PublicId::FORMAT))->description('UUID de media (list_media), en orden de publicacion'),
            'targets' => $schema->array()->items($schema->object([
                'account_id' => $schema->string()->format(PublicId::FORMAT)->description('UUID de la cuenta (list_accounts)')->required(),
                'content_type' => $schema->string()->description('Uno de content_types de la cuenta')->required(),
                'text' => $schema->string()->description('Texto PROPIO de este destino. Omitido o null = vinculado a la plantilla (text de la publicacion); una cadena con contenido = ese texto se publica solo en este destino (vacia o solo espacios = vinculado). Se valida con los limites de su red'),
                'media' => $schema->array()->items($schema->object([
                    'id' => $schema->string()->format(PublicId::FORMAT)->description('UUID del recurso multimedia (list_media)')->required(),
                    'alt' => $schema->string()->description('Texto alternativo propio de este destino (hasta 1000 caracteres; solo imagenes de Instagram imagen/carrusel, Facebook foto, Threads imagen/carrusel, LinkedIn imagen/varias imagenes, Pinterest pin de imagen y Bluesky)'),
                    'cover_id' => $schema->string()->format(PublicId::FORMAT)->nullable()->description('UUID de la portada (solo Instagram Reel, YouTube video y Short, LinkedIn video y Pinterest video)'),
                ]))->description('Media PROPIA de este destino, en orden de publicacion, con su alt y portada. Omitido o null = el destino publica la media comun (media_ids); una lista = solo esos archivos, en ese orden ([] = sin media). Se valida con las reglas de su red y get_post devuelve media (la propia) y effective_media (lo que se publica)'),
                'manual' => $schema->boolean()->description('true = publicacion manual: el destino NO se envia a la red; a la hora programada se avisa y se marca como publicado con mark_post_published'),
                'first_comment' => $schema->string()->description('Primer comentario de este destino (Instagram, Facebook y YouTube; no TikTok ni Stories): se publica como comentario de la cuenta justo despues de publicar. Omitido o vacio = sin comentario. Maximo por red: Instagram 2200, Facebook 8000, YouTube 10000 (en YouTube la cuenta debe haberse reconectado con el permiso de comentarios; si no, el comentario queda fallido con el motivo). Su estado sale en get_post. Una vez publicado el destino no se edita por MCP'),
                'options' => $schema->object()->description('Opciones por red (mismas reglas que la web; una opcion que la red o la cuenta no admite da error del destino). Instagram imagen/Reel/carrusel: collaborators (lista de hasta 3 usuarios, se invita al publicar), is_ai_generated (booleano por publicacion); se eliminan al pasar a Story. Instagram Reels: share_to_feed, instagram_audio={audio_id:string del catalogo, audio_volume:entero 1-100, video_volume:entero 1-100}; instagram_audio=null quita la pista. Busca con search_instagram_audio y renueva la preescucha con get_instagram_audio. Solo Reels conectados mediante Facebook; no se almacena la URL temporal. Facebook: link en texto; facebook_title (texto hasta 255 caracteres) en videos y Reels; place (id numerico de la Pagina de un lugar) en texto y fotos. YouTube: title, privacy (public|unlisted|private), shorts_hashtag, category_id (numerico), tags (lista, se recortan a 500 caracteres en total), made_for_kids, notify_subscribers, contains_synthetic_media. TikTok: auto_add_music (booleano solo en tiktok_photo con publicacion directa; TikTok elige la musica recomendada, no una cancion concreta), privacy_level, disable_comment y, solo con la publicacion directa de la cuenta, disable_duet y disable_stitch (solo video), brand_organic_toggle, brand_content_toggle (no puede ser privado), is_aigc. Instagram imagen/Reel/carrusel: location_id (id numerico de la Pagina de un lugar de Facebook; el MCP no busca lugares, la web si); solo imagenes: user_tags=[{username, x, y}] (hasta 20, coordenadas 0-1). LinkedIn: linkedin_visibility (PUBLIC|CONNECTIONS; las paginas solo PUBLIC), linkedin_disable_reshare (booleano). Pinterest: pinterest_board_id (OBLIGATORIO, id numerico; list_accounts da los tableros conocidos en pinterest.boards), pinterest_title (hasta 100), pinterest_link (URL https de destino). Mastodon: mastodon_visibility (public por defecto, unlisted, private o direct; list_accounts da los limites de la instancia en limits). Los presets de la web no se tocan desde el MCP'),
            ]))->description('Cuentas y tipo de contenido de destino'),
        ];
    }

    /**
     * @param  array<string, mixed>  $extra  reglas adicionales (brand_id / post_id)
     * @return array<string, mixed> datos para PostService
     */
    protected function validatedPayload(Request $request, array $extra): array
    {
        $rules = array_merge($extra, (new PostRequest)->rules());
        $rules['media_ids'] = $rules['media'];
        $rules['media_ids.*'] = $rules['media.*'];
        unset($rules['media'], $rules['media.*']);

        $data = $request->validate($rules);
        $data['media'] = $data['media_ids'] ?? [];
        unset($data['media_ids']);

        return PostRequest::internalPayload($request->user(), $data);
    }
}
