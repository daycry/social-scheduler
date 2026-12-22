@extends('legal.layout')
@section('title', 'Política de privacidad')
@section('content')
<h1>Política de privacidad</h1>
<p lang="en"><a href="#youtube-en">Google and YouTube data use in English</a></p>
<p>{{ config('app.name') }} es una aplicación web para planificar, programar y publicar contenido y consultar estadísticas de las cuentas de redes sociales que cada usuario conecta voluntariamente (Facebook, Instagram, Threads, YouTube, TikTok, Pinterest, LinkedIn, Bluesky, Mastodon y Telegram). Cada usuario solo conecta cuentas propias o que gestiona, y la aplicación nunca accede a cuentas de terceros.</p>

<h2>Qué datos tratamos</h2>
<ul>
    <li>Datos de la cuenta de la aplicación: nombre, email y contraseña (cifrada).</li>
    <li>Tokens de acceso que conceden las redes al conectar una cuenta. Los guardamos cifrados para realizar las acciones autorizadas por el titular, como publicar, gestionar comentarios y consultar estadísticas.</li>
    <li>Contenido que el titular sube para publicar (textos, imágenes y vídeos) y las métricas que devuelven las redes.</li>
    <li>Comentarios que terceros dejan en las publicaciones del titular (nombre público del autor y texto), que se guardan para mostrarlos en el buzón y permitir responderlos u ocultarlos. Son datos de otras personas: solo se usan para esa gestión y se eliminan al borrar la cuenta. Para YouTube también se eliminan al retirar la autorización.</li>
    <li>Datos públicos de cuentas de la competencia que el titular decide seguir, incluidos los canales, vídeos y estadísticas públicas de YouTube.</li>
    <li>Estadísticas de campañas de Meta Ads (solo lectura) si el titular concede ese permiso.</li>
    <li>Páginas de enlaces (SmartLinks) que el titular publica: son públicas y se muestran sin registro; solo se guardan contadores diarios agregados de visitas y clics, sin IP ni agente de usuario ni cookies.</li>
</ul>

<h2>Para qué los usamos</h2>
<p>Usamos los datos para prestar las funciones que el titular utiliza, como programar y publicar contenido, gestionar comentarios, mostrar estadísticas e informes y ejecutar las funciones de IA que solicita. No vendemos datos ni los usamos con fines publicitarios.</p>

<h2>Con quién se comparten</h2>
<p>Con la red social de destino al publicar o consultar estadísticas y con el proveedor de almacenamiento de los ficheros subidos. Cuando el titular solicita una función de IA, se usan los proveedores indicados a continuación.</p>
@if (config('social.ai.enabled'))
<p>Asistente de redacción: solo cuando el titular lo pide, se envía a Anthropic (Claude) lo que necesita cada función. «Sugerir texto»: la idea breve que escribe, el nombre de la marca y la red de destino. «Retocar»: el texto que está redactando, sin correos, teléfonos ni enlaces, el nombre de la marca y la red de destino. «Escribe cuándo»: la frase que escribe, la fecha de hoy, la zona horaria y la lista de redes. «Adaptar a cada red»: el texto de la publicación que está redactando, el nombre de la marca y la red y el tipo de contenido de cada destino. «Plan de contenido»: el briefing que escribe (hasta 1000 caracteres), el nombre de la marca, la fecha de hoy, la zona horaria y, de cada cuenta de solo texto de la marca, su identificador interno, su red y su límite de caracteres. «Generar» texto alternativo: la imagen elegida, reducida de tamaño. Antes del envío se eliminan correos, teléfonos y enlaces de los textos del asistente de redacción. Al sugerir, retocar o adaptar texto, proponer un plan de contenido o generar texto desde una descripción en Studio, también se usan la voz y la guía de estilo guardadas en la ficha de la marca, con los datos de contacto redactados. Las llamadas usan los datos de cada función. Las mejores horas del plan se consultan en el servidor. No se envía el historial de publicaciones.</p>
<p>«Resumen semanal» (solo si el titular activa su párrafo de IA): una vez por semana, sin que el titular tenga la pantalla abierta, se envían el nombre de la marca y las cifras agregadas de la semana anterior, calculadas sin YouTube (seguidores, visualizaciones, alcance, interacciones y publicaciones publicadas), nunca textos de publicaciones, correos ni datos de cuentas. Una marca que solo tiene YouTube no se envía. Es opcional y puede desactivarse.</p>
@endif
<p>Imágenes de Studio: si el titular pide una imagen, se envían la descripción y, en una edición, los datos de la imagen elegida al proveedor seleccionado (OpenAI o Google, según la configuración). La guía de estilo, con datos de contacto redactados, y hasta ocho colores de la paleta se copian al trabajo para conservar el encargo mientras está en cola. Esos datos acompañan la solicitud de generación. La descripción de la imagen se envía tal como se escribió.</p>

<h2>Conservación y borrado</h2>
<p>Al desconectar una cuenta se eliminan sus tokens. El apartado Google y YouTube detalla la revocación, los plazos del borrado y el contenido propio que se conserva. El titular puede borrar sus publicaciones, ficheros, informes y su cuenta en cualquier momento; también puede revocar el acceso desde la configuración de cada red.</p>

<h2>Contacto</h2>
<p>Para cualquier consulta sobre privacidad: <a href="mailto:{{ config('legal.contact_email') }}">{{ config('legal.contact_email') }}</a>.</p>
@include('legal.youtube')
@endsection
