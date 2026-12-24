# APG Multisite Suite

**Versión:** 2.3.1 · **Requiere:** WordPress 6.6, PHP 7.4 · **Licencia:** GPL v3 o posterior

Enlaza los sitios de tu red WordPress Multisite: medios compartidos, usuarios sincronizados, un idioma por sitio con su selector de idioma, clonado y entorno de pruebas.

## Descripción

**APG Multisite Suite** convierte los sitios de una red WordPress Multisite en un único proyecto enlazado. Cada función es un módulo que activas cuando lo necesitas, y cada módulo decide qué sitios están enlazados.

### De una web a una red

- Convierte una web en el sitio principal de una red desde *Herramientas → APG Multisite Suite*, con todas sus direcciones como estaban.
- Lista de sitios con el ID y el icono de cada sitio, su tema y sus plugins activos, su último acceso y una marca en los sitios ocultos a los buscadores.
- Elige, sitio a sitio, qué plugins pueden activar sus administradores.
- Grupos de sitios: grupos con nombre para filtrar la lista de sitios, con acciones en lote para añadir o quitar sitios.
- Columna Activo en Plugins y Temas de la red, y vista Sin usar de los plugins.

### Medios

- Comparte cada subida con los sitios enlazados sin duplicar el archivo: cada sitio tiene su propio elemento de medios, enlazado a un único archivo en el disco.
- Una columna de la biblioteca de medios muestra los sitios que comparten cada elemento.

### Usuarios

- Quien se une a un sitio se une también a los sitios enlazados, con el perfil que elijas y sin los perfiles que dejes fuera.

### Contenido

- Un idioma por sitio: enlaza cada entrada, página, producto o término con sus traducciones, o duplícalo para traducirlo.
- Traducción automática de los duplicados con los conectores de IA de WordPress 7.0.
- Productos simples de WooCommerce duplicados como traducciones.
- Selector de idioma en los menús, también dentro del bloque Navegación de los temas de bloques, como bloque, widget o shortcode, y etiquetas hreflang, también en los sitemaps XML de WordPress, Rank Math, Yoast SEO, SEOPress, All in One SEO y Slim SEO.

### Ajustes, clonado y entorno de pruebas

- Copia menús, widgets y los menús de navegación de los temas de bloques de un sitio a otros.
- Clona un sitio en uno nuevo, y busca y reemplaza textos en cualquier sitio.
- Una copia de pruebas de un sitio de la red, para probar los cambios antes de hacerlos a mano en producción.
- Exporta un sitio en un paquete e impórtalo como sitio nuevo o sobre uno existente.

### Salir del plugin

- Da a un sitio su propia copia de los archivos compartidos; las traducciones y los usuarios se quedan donde están: desactivar el plugin no hace perder nada.

### Versión Pro

[APG Multisite Suite Pro](https://artprojectgroup.es/tienda/apg-multisite-suite) añade el trabajo en bloque y la sincronización en los dos sentidos: replicación de medios, borrado compartido, sincronización de usuarios en bloque, traducción automática con DeepL, Google, OpenAI, Claude y otros proveedores, el convertidor de WPML y Polylang, tiendas de WooCommerce enlazadas con un stock común, paso a producción del entorno de pruebas, clonado sobre sitios existentes, paquetes de la red, copias de seguridad, activación de plugins en lote en sitios y grupos, plugins y tema de los sitios nuevos, y gestores de red delegados.

## Instalación

1. Sube el plugin a `/wp-content/plugins/` o instálalo desde *Plugins → Añadir nuevo*.
2. Actívalo en toda la red desde *Administrador de la red → Plugins*. En una web sola, actívalo y usa *Herramientas → APG Multisite Suite* para convertirla en una red.
3. Activa los módulos que necesites en *Administrador de la red → Ajustes → APG Multisite Suite* y elige qué sitios enlaza cada uno.

## Documentación

En [nuestra documentación](https://artprojectgroup.es/documentacion/apg-multisite-suite), con las funciones de la versión Pro marcadas. [En inglés](https://artprojectgroup.com/documentation/apg-multisite-suite).

## Registro de cambios

### 2.3.1

- Corregido: funciona sobre SQLite, como en WordPress Playground: los trabajos ya no esperan a otro que no existe, y el clonado y el entorno de pruebas copian bien las tablas.

### 2.3.0

- Corregido: la clave del traductor automático ya no se pierde al cambiar las claves de seguridad de WordPress, nunca se guarda sin cifrar y, si no se puede leer, la pantalla lo avisa.
- Corregido: guardar los ajustes con un plugin desactivado o con otro tema ya no borra los roles, tipos de contenido, ubicaciones de menú o tiendas que ofrecían; se muestran como «(no disponible ahora)».

### 2.2.1

- Corregido: en una web sola con WooCommerce, guardar un producto o cambiar su stock daba un error fatal.

### 2.2.0

- Nuevo: bloque del selector de idioma dentro del bloque Navegación de los temas de bloques.
- Nuevo: la copia de ajustes copia también los menús de navegación de los temas de bloques, y un clon sin contenido conserva las plantillas, estilos globales, fuentes y menús del origen.
- Nuevo: publicar o enlazar una traducción y copiar ajustes purgan la caché de páginas de los sitios afectados.
- Nuevo: hreflang en los sitemaps de SEOPress, All in One SEO y Slim SEO; los títulos y descripciones de All in One SEO se duplican con la traducción.
- Nuevo: la marca [Test] de los sitios de pruebas se traduce al idioma del sitio.
- Nuevo: grupos de sitios: crea grupos con nombre en Sitios → Grupos de sitios, filtra por grupo la lista de sitios y añade o quita sitios en lote.
- Nuevo: Plugins y Temas de la red muestran en qué sitios está activo cada uno, y Plugins tiene la vista Sin usar.
- Corregido: la traducción automática traduce ya los menús, botones y etiquetas de los bloques del núcleo, y conserva el slug de plantillas, menús, patrones y atributos de producto.
- Corregido: al duplicar o traducir, las categorías de los menús, los bloques Consulta y de productos de WooCommerce, los formularios y elementos globales de Avada, los módulos globales de Divi y la categoría principal e imágenes sociales de Yoast SEO, Rank Math y SEOPress apuntan al sitio de destino.
- Corregido: el contenido de un superadministrador conserva sus iframes y formularios cuando lo duplica un administrador del sitio; cuando se pierde HTML, la pestaña Actividad dice qué.
- Corregido: la tabla del perfil en cada sitio, en Usuarios, ya no pega el texto a los bordes.
- Corregido: al copiar plantillas, partes de plantilla y menús de navegación de bloques, sus imágenes, portadas, galerías, archivos, vídeos y fondos apuntan a los medios del sitio de destino, igual que los fondos de los estilos globales y del contenido duplicado.
- Corregido: las fuentes copiadas que se renombran en el destino se renombran también en sus estilos globales, y deshacer la copia borra los ficheros de fuente que añadió.

### 2.1.2

- Corregido: la comprobación de Tareas programadas salía siempre en verde; con WP-Cron desactivado avisa sólo si hay tareas con más de 15 minutos de retraso.

### 2.1.1

- Primera versión pública.
