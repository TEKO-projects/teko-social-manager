# Prompt: estilo de diseño "Teko Studio" (dashboard oscuro cálido, estilo cristal)

> Copia todo lo que está debajo de la línea y pégalo en el chat del proyecto donde quieras aplicar este estilo.

---

Quiero que la interfaz de este proyecto siga el sistema de diseño **"Teko Studio"**, el de mi dashboard Teko Social. Es un dashboard **oscuro cálido**, con superficies por capas, un único color de acento, pasteles solo para contenido y detalles de **cristal** en menús, avisos y campos. Primero lee cómo está construida la UI de este proyecto (framework, librería de componentes, CSS) y dime en pocas líneas cómo vas a aplicarlo; luego implementa **sin romper la funcionalidad existente**. Reutiliza los componentes que ya existan y cambia solo lo necesario.

## 1. Pila y bases
- Tailwind CSS v4 (tokens en `@theme inline`), componentes estilo shadcn/ui (Radix), iconos **lucide-react** (trazo fino: `strokeWidth={1.75}`), tema por clase `.dark` y/o `[data-theme="dark"]`. Si el proyecto usa otra pila, replica los tokens y las reglas con sus herramientas.
- **Tema oscuro por defecto**, con tema claro equivalente. Todo color sale de variables CSS: nada de colores fijos en los componentes (si algo se ve bien solo en oscuro, está mal).
- Tipografía: **Manrope** para toda la interfaz (400/500/600) y **IBM Plex Mono** (400/500) solo para datos técnicos. Títulos con `letter-spacing: -0.02em` y peso 600. Números de métricas con `tabular-nums`.
- Interfaz en **español**.

## 2. Tokens de color (pégalos tal cual y adáptalos al sistema del proyecto)
```css
:root, [data-theme="light"] {
  --background:#ecebe6; --foreground:#121212; --card:#f7f6f2; --card-hover:#efeee9;
  --popover:#fbfaf7; --popover-foreground:#121212; --primary:#121212; --primary-foreground:#f7f6f2;
  --secondary:#e3e1db; --muted:#e6e4de; --muted-foreground:#6d6b66; --accent:#e3e1db;
  --border:#dad8d1; --input:#d3d1ca; --ring:#8b8a85; --frame:#dedcd5;
  --sidebar:#f7f6f2; --sidebar-accent:#e6e4de; --sidebar-border:#dad8d1; --sidebar-muted:#6d6b66;
  --signal:#4c7a12; --signal-soft:rgba(76,122,18,.12);
  --success:#3f8f5f; --warning:#a8762a; --error:#b4454a; --error-light:#f4e4e4; --error-border:#e5c2c3; --info:#3d6a99;
  --shadow-color:rgba(18,18,18,.05); --shadow-md:rgba(18,18,18,.08); --shadow-lg:rgba(18,18,18,.12);
}
.dark, [data-theme="dark"] {
  --background:#0e0e10; --foreground:#efefec; --card:#18181b; --card-hover:#1e1e22;
  --popover:#1b1b1e; --popover-foreground:#efefec; --primary:#d7f36a; --primary-foreground:#141414;
  --secondary:#222226; --muted:#1f1f23; --muted-foreground:#8d8d93; --accent:#26262b;
  --border:#29292e; --input:#2e2e34; --ring:#5a5a62; --frame:#0a0a0b;
  --sidebar:#141416; --sidebar-accent:#222226; --sidebar-border:#232327; --sidebar-muted:#8d8d93;
  --signal:#9cf06b; --signal-soft:rgba(156,240,107,.14);
  --success:#7fcf95; --warning:#e5c26b; --error:#ef8a85; --error-light:rgba(239,138,133,.12); --error-border:rgba(239,138,133,.26); --info:#8fb4ef;
  --shadow-color:rgba(0,0,0,.35); --shadow-md:rgba(0,0,0,.45); --shadow-lg:rgba(0,0,0,.6);
}
/* Pasteles de contenido: iguales en ambos temas, SIEMPRE con texto oscuro (#141414) encima */
:root { --lilac:#c4b5fd; --mint:#a7e8c9; --butter:#f6e27f; --rose:#f7a8cf; --sky:#a9cdf5; --peach:#f7c09b; --ink:#141414; --radius:.875rem; }
```
**Regla de color:** un solo acento, el **lima** (`--primary` en oscuro, `#d7f36a`), para la acción principal y el estado activo. Los **pasteles** se reservan para contenido (campañas, tipos de post, tarjetas de métricas, eventos de calendario), nunca para botones ni navegación. Rojo/verde/dorado solo para estados (error/éxito/aviso) y siempre **sutiles**.

## 3. Estructura de la aplicación
- **Marco tipo app de escritorio:** contenedor a pantalla completa (`h-screen`, `overflow-hidden`) con fondo `--frame`, `padding: 8px` y `gap: 8px`. Dentro: barra lateral + panel de contenido. **Solo el contenido hace scroll** (`overflow-y-auto`); barra lateral y encabezado quedan fijos.
- **Barra lateral:** `rounded-[22px]`, fondo `--sidebar`, borde `--sidebar-border`; 68 px (solo iconos) en pantallas medianas y 256 px con etiquetas desde `lg`. Grupos con título en mayúsculas diminutas (`10.5px`, `tracking-[0.14em]`, `--sidebar-muted` al 70 %). Ítem: `h-9`, `rounded-xl`, `13.5px`; activo = fondo `--sidebar-accent` + texto pleno + filo interior de luz (`inset 0 1px 0 rgba(255,255,255,.05)`); inactivo = apagado con hover al 50 %.
- **Panel de contenido:** `rounded-[22px]`, fondo `--background`, borde `--border`, `overflow-hidden`; padding `px-4 py-6 sm:px-7`.
- **Encabezado:** altura 72 px, `sticky top-0`, borde inferior, fondo `--background` al 85 % con `backdrop-blur-md`. A la izquierda: sección en `11px` apagado y título en `19px/600`. A la derecha: buscador en píldora (`h-10`, `rounded-full`, `--card`), indicadores de estado, campana, tema y avatar.

## 4. Componentes (cómo deben verse)
- **Tarjeta (`.teko-card`):** fondo `--card`, borde 1 px `--border`, radio `1.125rem`, y un **filo de luz arriba**: `box-shadow: inset 0 1px 0 color-mix(in srgb, var(--foreground) 4%, transparent)`. Sin sombras pesadas.
- **Botones:** **píldora completa** (`rounded-full`), altura 36 px (`h-9`), `text-sm font-medium`. Primario = lima con texto oscuro; `outline` = borde `--border` sobre `--background`; `ghost` = solo hover; `destructive` = fondo rojo al 10-20 % con texto rojo (nunca rojo sólido con texto blanco). Pequeños `h-7` para acciones en línea.
- **Pestañas en píldora (`.pill-track`):** contenedor hundido (`border-radius:999px`, padding 4 px, fondo `color-mix(in srgb, var(--frame) 70%, var(--background))`, borde y sombra interior), opciones de 30 px; la activa va **en relieve** (degradado `--accent → --secondary`, filo claro arriba, sombra suave) con un **punto luminoso** `.glow-dot` (6 px, `--signal`, halo `0 0 0 3px var(--signal-soft), 0 0 12px var(--signal)`).
- **Campos:** `.ui-control` con radio `.75rem`, fondo `--card`, borde `--input`, foco con borde `--ring` + halo `0 0 0 3px color-mix(in srgb, var(--ring) 25%, transparent)`. En pantallas de acceso, **campos de cristal** de 52 px (`rounded-[14px]`, degradado blanco 7 % → 3 %, borde `rgba(255,255,255,.09)`, filo interior, foco en lima).
- **Menús y desplegables:** fondo `--popover`, `rounded-lg/xl`, anillo `ring-1 ring-foreground/10`, sombra media, entrada suave (fade + deslizamiento de 4-8 px, ~100 ms).
- **Notificaciones (toasts):** **cristal**: `bg-popover/75`, `backdrop-blur-xl`, `rounded-2xl`, `ring-1 ring-foreground/10`, sombra `shadow-xl`. Arriba a la derecha, máximo ancho `24rem`, se cierran solas a los 7 s. El color solo vive en un **círculo tintado con el icono** (`color-mix(in srgb, <color> 16%, transparent)`); **sin bordes laterales de colores ni fondos rojos con letra blanca**. Título `14px/600`, descripción `12px` apagada, botón de cerrar redondo.
- **Diálogos de confirmación:** para todo lo que borre, disuelva, desconecte o cambie datos, usa un diálogo propio (nunca `alert()` ni `confirm()` del navegador) con título claro, explicación de lo que va a pasar, vista previa cuando ayude, botón secundario "Cancelar" y botón principal con la acción concreta ("Eliminar", "Disolver"…); `destructive` solo si borra.
- **Tarjetas de métricas:** `rounded-[18px]`, padding 16 px, **fondo pastel + texto `--ink`**, número `28px/600` con `tabular-nums` y etiqueta de `12px` al 70 % de opacidad.
- **Chips de estado:** píldoras pequeñas (`~10.5px`) con fondo claro y texto oscuro (ej. "Borrador"), sobre imágenes con degradado inferior negro al 65 %.
- **Lienzos:** fondo punteado `.dot-grid` (`radial-gradient` de 1 px al 9 % del foreground, rejilla de 18 px) para zonas de trabajo tipo feed/calendario; mosaicos de imagen con separación de 3 px y proporción 3:4 / 4:5.
- **Barras de progreso:** altura 8 px, `rounded-full`, pista `--muted`; relleno verde, **ámbar al 80 %** y **rojo al 95 %**.
- **Scrollbars:** finas (8 px), pulgar `--border`, sin pista.

## 5. Movimiento y detalles
- Animaciones **discretas**: entrada de página 0.3 s `ease-out` (fade + subida de 6 px), listas con retraso escalonado de 40 ms. Respeta `prefers-reduced-motion` (duraciones ≈ 0).
- Transiciones de color/fondo 150 ms. Nada de rebotes ni efectos llamativos.
- Pantallas de acceso: panel dividido (foto a la izquierda que rota con fundido y zoom lento; formulario de cristal a la derecha), siempre oscuras, con luz cálida radial detrás.

## 6. Accesibilidad y calidad
- Contraste suficiente en ambos temas; foco visible en todo elemento interactivo; `aria-label` en botones de solo icono; roles correctos (`tablist`, `dialog`, `alert`/`status` en avisos).
- Responsive: barra lateral colapsa a iconos en pantallas medianas; sin scroll horizontal; márgenes laterales de 16 px en móvil.
- Estados vacíos con texto amable y una acción clara; estados de carga con esqueletos o `animate-pulse`, nunca saltos de layout.

## 7. Lo que NO quiero (correcciones que ya me tocó pedir)
- Etiquetas o avisos con **fondo rojo/rosado y letra blanca** o con **borde grueso de color**. Para destacar usa cristal, un icono tintado y un acento sutil.
- Textos recortados o globos de anotación que se encimen.
- Colores fijos que se rompen al cambiar de tema.
- Cuadros nativos del navegador (`alert`/`confirm`) para avisos o confirmaciones.
- Cambios de funcionalidad no pedidos. Si algo choca con la UI existente, dímelo y propón la alternativa más simple antes de implementar.

## 8. Entrega
Aplica el estilo por capas (primero tokens y fuentes, luego marco y navegación, luego componentes y pantallas), verifica type-check, lint y build, haz el commit **sin push**, y termina con un resumen corto: qué cambiaste, qué NO pudiste verificar visualmente y qué debo revisar yo en pantalla. No uses vista previa ni abras el navegador para verificar, salvo que yo lo pida.
