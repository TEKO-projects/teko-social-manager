<?php

namespace Database\Seeders;

use App\Models\SocialCredential;
use App\Models\WhatsappBot;
use App\Models\WhatsappRule;
use Illuminate\Database\Seeder;

/**
 * Carga el bot de WhatsApp de TEKO (teko.do) con su información pública: servicios, planes, portafolio y contacto.
 * Uso en Railway: php artisan db:seed --class=TekoWhatsappBotSeeder --force
 * Es idempotente: actualiza por nombre las reglas de TEKO y deja las demás reglas al final del menú.
 * Los precios no se inventan: el sitio cotiza cada proyecto, así que el bot lleva a cotizar o a un asesor.
 */
class TekoWhatsappBotSeeder extends Seeder
{
    private const PHONE_NUMBER_ID = '1518619064666627'; // número de TEKO: +1 849 594 0040

    private const BOT = [
        'welcome_text' => "¡Hola, {nombre}! 👋 Bienvenido a *TEKO*, desarrollo de software y transformación digital.\n\nCreamos páginas web, apps móviles, sistemas a medida y automatizaciones para negocios en RD, EE. UU. y LATAM.\n\n¿En qué te ayudamos? Elige una opción 👇",
        'away_text' => 'Ahora mismo nuestro equipo está fuera de horario 🌙. El asistente te ayuda con todo lo que necesites y una persona te responde en cuanto volvamos (respondemos en menos de 24 h laborales).',
        'handoff_text' => "¡Listo, {nombre}! Te paso con una persona del equipo de TEKO 🙌. Mientras tanto, cuéntanos en un mensaje qué necesitas (tipo de proyecto, idea y fecha ideal) para llegar con una propuesta.\n\nTambién puedes escribirnos a info@teko.do.",
        'handoff_keywords' => ['asesor', 'agente', 'humano', 'persona', 'representante', 'hablar con alguien', 'llamar', 'llamada'],
    ];

    // Las 9 primeras forman el menú (en este orden); el resto responde por palabra clave o desde los botones.
    private const RULES = [
        ['name' => 'Servicios', 'keywords' => ['servicio', 'servicios', 'que hacen', 'que ofrecen', 'a que se dedican', 'catalogo'], 'buttons' => ['Software a medida', 'Páginas web'],
            'reply_text' => "En *TEKO* cubrimos todo el camino digital de tu negocio:\n\n🎨 *Diseño y branding*: logo, identidad visual, UX/UI, pitch decks.\n💻 *Desarrollo*: páginas web, tiendas online, sistemas a medida, apps móviles, APIs.\n⚙️ *Automatización*: chatbots de WhatsApp, notificaciones, integraciones con pagos, CRMs y ERPs.\n☁️ *Cloud*: hosting, dominios, servidores, DevOps y soporte mensual.\n🚀 *Microservicios*: soluciones puntuales listas para usar.\n\nElige uno para ver más 👇"],
        ['name' => 'Software a medida', 'keywords' => ['software', 'sistema', 'sistemas', 'plataforma', 'a medida', 'panel', 'erp', 'crm', 'portal', 'inventario', 'facturacion', 'backoffice'], 'buttons' => ['Cotizar proyecto', 'Portafolio'],
            'reply_text' => "Construimos *sistemas a medida* pensados para cómo trabaja tu negocio:\n\n• Plataformas web para clientes, pedidos, inventario o citas\n• Paneles de administración con roles y permisos\n• Portales de clientes (estados, documentos, facturas)\n• APIs que conectan con pagos, CRMs y ERPs\n• Publicación en la nube, monitoreo, respaldos y soporte\n\nIdeal si hoy operas con Excel, WhatsApp y papel, o si tu sistema actual no se adapta a ti. Un sistema sencillo puede estar listo en pocas semanas; tras una reunión te damos un plan por etapas."],
        ['name' => 'Apps móviles', 'keywords' => ['app', 'apps', 'aplicacion', 'aplicaciones', 'movil', 'moviles', 'android', 'iphone', 'ios', 'play store', 'app store'], 'buttons' => ['Cotizar proyecto', 'Portafolio'],
            'reply_text' => "Desarrollamos *apps para iOS y Android* con un solo equipo de principio a fin:\n\n• Diseño UX/UI y prototipo en Figma antes de programar\n• Una sola base de código cuando conviene (menos costo y tiempo)\n• Backend, base de datos y panel para administrar la app\n• Pagos, mapas y notificaciones integrados\n• Publicación en App Store y Google Play\n• Mantenimiento después del lanzamiento\n\nSolo necesitas tener claro el problema que resuelve tu app; te ayudamos a definir la primera versión."],
        ['name' => 'Páginas web', 'keywords' => ['web', 'pagina', 'paginas', 'sitio', 'website', 'landing', 'tienda online', 'ecommerce', 'e commerce', 'tienda virtual', 'seo', 'google'], 'buttons' => ['Cotizar proyecto', 'Planes y precios'],
            'reply_text' => "Hacemos *páginas web y tiendas online* a medida con Next.js:\n\n• Diseño pensado para que te escriban o te compren\n• Rápidas y perfectas en el celular\n• SEO técnico desde el día uno para aparecer en Google\n• Tienda con catálogo, carrito y cobro en línea\n• Dominio, hosting y SSL configurados por nosotros\n• Panel para que edites textos, fotos y productos tú mismo\n\nEl precio depende de las secciones y funciones; cotizamos sin compromiso."],
        ['name' => 'Automatización', 'keywords' => ['automatizacion', 'automatizar', 'chatbot', 'bot', 'whatsapp', 'integracion', 'integraciones', 'api', 'apis', 'notificaciones', 'recordatorios'], 'buttons' => ['Cotizar proyecto', 'Microservicios'],
            'reply_text' => "Conectamos y automatizamos tu negocio 🤖:\n\n• *Chatbots de WhatsApp* 24/7 (como este 😉): preguntas frecuentes, pedidos, reservas y paso a una persona\n• *Notificaciones automáticas* de citas, pagos y entregas\n• *Integraciones* con pasarelas de pago, CRMs, ERPs y correo\n• *APIs a medida* para que tus sistemas hablen entre sí\n• Monitoreo, alertas y soporte mensual\n\nCuéntanos qué tarea repites todos los días y la convertimos en un flujo automático."],
        ['name' => 'Planes y precios', 'keywords' => ['precio', 'precios', 'costo', 'costos', 'cuanto cuesta', 'cuanto vale', 'cuanto cobran', 'tarifa', 'tarifas', 'plan', 'planes', 'presupuesto'], 'buttons' => ['Cotizar proyecto', 'Microservicios'],
            'reply_text' => "Tenemos 3 planes y cada proyecto se *cotiza a medida*, sin compromiso:\n\n🟢 *Starter*: landing page, diseño responsivo, formulario de contacto y SEO básico.\n⭐ *Professional* (el más popular): sitio web completo, panel administrativo, API, base de datos y SEO avanzado.\n🏢 *Enterprise*: arquitectura personalizada, integraciones, escalabilidad y soporte prioritario.\n\nPara darte un precio exacto necesitamos conocer tu proyecto. Más detalles: teko.do/precios"],
        ['name' => 'Microservicios', 'keywords' => ['microservicio', 'microservicios', 'menu qr', 'qr', 'certificado', 'certificados', 'flyer', 'flyers', 'nfc', 'tarjeta digital', 'link de cobro', 'formulario de pedidos'], 'buttons' => ['Cotizar proyecto'],
            'reply_text' => "Soluciones puntuales *listas para usar*:\n\n• Menú digital QR para restaurantes\n• Badges y certificados con validación QR\n• Flyers y piezas para redes (pack mensual)\n• Landing page con dominio y hosting por 1 año\n• Sistema de cotizaciones y facturas PDF\n• Formulario de pedidos o reservas conectado a WhatsApp\n• Link de cobro (transferencia o tarjeta)\n• CRM básico\n• Chatbot de WhatsApp 24/7\n• Recordatorios automáticos por WhatsApp\n• Tarjeta digital NFC + QR\n• Kit de plantillas para redes\n\nDinos cuál te interesa y te damos el precio."],
        ['name' => 'Portafolio', 'keywords' => ['portafolio', 'portfolio', 'proyectos', 'trabajos', 'ejemplos', 'casos', 'clientes', 'experiencia'], 'buttons' => ['Cotizar proyecto', 'Sobre TEKO'],
            'reply_text' => "Algunos proyectos que hemos entregado:\n\n• Plataforma de citas médicas: +40 % de conversión\n• App de delivery gastronómico: 50k+ descargas\n• CRM empresarial: -60 % de tiempo operativo\n• E-commerce de moda: +220 % de ventas online\n• App de reservas de barbería por WhatsApp: reserva en 3 min\n• Landing SaaS B2B: +180 % de leads calificados\n• Facturación fiscal: 10k+ facturas al mes\n• Branding para una fintech y una agencia creativa\n\nMira más en teko.do/portafolio"],
        ['name' => 'Cotizar proyecto', 'keywords' => ['cotizar', 'cotizacion', 'cotizaciones', 'agendar', 'cita', 'reunion', 'empezar', 'contratar', 'quiero un', 'quiero una', 'necesito un', 'necesito una'], 'buttons' => ['Hablar con asesor'],
            'reply_text' => "¡Genial, {nombre}! 🚀 Para cotizar, respóndenos en un solo mensaje:\n\n1️⃣ ¿Qué necesitas? (web, app, sistema, automatización…)\n2️⃣ ¿Para qué negocio y qué problema quieres resolver?\n3️⃣ ¿Tienes fecha ideal o presupuesto aproximado?\n\nTe respondemos en menos de 24 h laborales con una propuesta y un plan claro. La primera reunión (30 min, sin compromiso) es para escucharte.\n\nTambién puedes usar el formulario en teko.do/contacto."],
        // ── Solo por palabra clave o botón ──
        ['name' => 'Diseño y branding', 'keywords' => ['diseno', 'branding', 'logo', 'logotipo', 'marca', 'identidad', 'ux', 'ui', 'figma', 'pitch', 'presentacion'], 'buttons' => ['Cotizar proyecto', 'Portafolio'],
            'reply_text' => "🎨 *Diseño y branding*:\n\n• Identidad visual: logo, colores, tipografía y guía de marca\n• Diseño de interfaces (UX/UI): wireframes y prototipos en Figma\n• Landing pages orientadas a conversión\n• Pitch decks para inversionistas y clientes, catálogos y presentaciones"],
        ['name' => 'Cloud y hosting', 'keywords' => ['hosting', 'servidor', 'servidores', 'dominio', 'dominios', 'dns', 'ssl', 'nube', 'cloud', 'aws', 'devops', 'correo corporativo'], 'buttons' => ['Cotizar proyecto', 'Soporte'],
            'reply_text' => "☁️ *Infraestructura y cloud*:\n\n• Servidores y hosting en AWS, Vercel, DigitalOcean y Cloudflare\n• Dominios, DNS y certificados SSL\n• Seguridad y respaldos automáticos\n• DevOps: despliegues automáticos y monitoreo con alertas\n• Consultoría: auditoría técnica, arquitectura y elección de tecnologías"],
        ['name' => 'Soporte', 'keywords' => ['soporte', 'mantenimiento', 'garantia', 'actualizaciones', 'despues de la entrega', 'error', 'falla', 'problema'], 'buttons' => ['Hablar con asesor'],
            'reply_text' => "🛠️ Todos nuestros proyectos incluyen un *período inicial de soporte y mantenimiento*. Después ofrecemos soporte técnico mensual: actualizaciones, correcciones y monitoreo de rendimiento.\n\nSi ya eres cliente y tienes un problema, toca *Hablar con asesor* y descríbelo."],
        ['name' => 'Tiempos de entrega', 'keywords' => ['cuanto tarda', 'cuanto tiempo', 'tiempo de entrega', 'tiempos', 'plazo', 'cuando estaria', 'demora', 'semanas'], 'buttons' => ['Cotizar proyecto'],
            'reply_text' => "⏱️ Depende del alcance, pero la mayoría de los proyectos se entregan *entre 2 y 8 semanas*. Trabajamos en sprints cortos con avances que puedes ver y comentar. Tras la primera reunión te damos un plan por etapas con fechas."],
        ['name' => 'Tecnologías', 'keywords' => ['tecnologia', 'tecnologias', 'stack', 'react', 'next', 'nextjs', 'python', 'laravel', 'node', 'lenguaje', 'programan'], 'buttons' => ['Software a medida'],
            'reply_text' => "💻 Trabajamos con tecnologías modernas: *React, Next.js, Node, Python, FastAPI, PostgreSQL, Docker* y servicios cloud. Elegimos el stack según tu proyecto para que sea rápido, seguro y fácil de mantener."],
        ['name' => 'Plataformas TEKO', 'keywords' => ['rapidito', 'social manager', 'tekamp', 'plataformas', 'carta digital', 'redes sociales', 'programar publicaciones'], 'buttons' => ['Hablar con asesor'],
            'reply_text' => "Además de proyectos a medida, tenemos plataformas propias:\n\n📱 *TEKO Social Manager*: programa publicaciones, mide tus redes y gestiona varias cuentas en un solo lugar → tekamp.teko.do\n🍽️ *Rapidito*: la carta digital para restaurantes, sin comisión por pedido → rapidito.do\n📂 *Portal de Clientes*: seguimiento de tu proyecto, entregables, reuniones y facturas."],
        ['name' => 'Sobre TEKO', 'keywords' => ['quienes son', 'quien es', 'empresa', 'equipo', 'nosotros', 'fundador', 'john marte', 'teko'], 'buttons' => ['Portafolio', 'Cotizar proyecto'],
            'reply_text' => "*TEKO* es tu partner tecnológico: un equipo de diseño e ingeniería que convierte ideas en productos digitales que funcionan.\n\n✅ +50 proyectos entregados\n🌎 12 países atendidos\n⭐ 98 % de satisfacción\n📅 6 años de experiencia\n\nLo lidera John Marte (Founder & Tech Lead). No vendemos horas, vendemos impacto: sprints cortos, código limpio y trato de socio."],
        ['name' => 'Contacto', 'keywords' => ['contacto', 'correo', 'email', 'telefono', 'ubicacion', 'direccion', 'donde estan', 'oficina', 'horario', 'internacional', 'otro pais', 'estados unidos'], 'buttons' => ['Cotizar proyecto', 'Hablar con asesor'],
            'reply_text' => "📬 *Contacto TEKO*\n\n• WhatsApp: +1 849 594 0040 (este chat)\n• Correo: info@teko.do\n• Web: teko.do/contacto\n• Trabajamos de forma remota con clientes de toda RD, EE. UU. y Latinoamérica\n• Respondemos en menos de 24 h laborales"],
    ];

    public function run(): void
    {
        $cred = SocialCredential::where('platform', 'whatsapp')->where('meta_user_id', self::PHONE_NUMBER_ID)->first();
        if (!$cred) {
            $this->command?->warn('TekoWhatsappBotSeeder: el número de TEKO no está conectado en ninguna cuenta; no se hizo nada.');

            return;
        }
        $userId = $cred->user_id;

        WhatsappBot::firstOrCreate(['user_id' => $userId])->fill(self::BOT)->save();

        $names = array_column(self::RULES, 'name');
        // Las reglas que ya tenía el usuario y no son de TEKO pasan detrás, para que el menú muestre las de TEKO.
        WhatsappRule::where('user_id', $userId)->whereNotIn('name', $names)->increment('position', 100);
        foreach (self::RULES as $i => $rule) {
            WhatsappRule::updateOrCreate(['user_id' => $userId, 'name' => $rule['name']], $rule + ['enabled' => true, 'position' => $i + 1]);
        }

        $this->command?->info('Bot de TEKO cargado: ' . count(self::RULES) . ' respuestas.');
    }
}
