# APG Multisite Suite

**Versión:** 2.1.2 · **Requiere:** WordPress 6.6, PHP 7.4 · **Licencia:** GPL v3 o posterior

Enlaza los sitios de tu red WordPress Multisite: medios compartidos, usuarios sincronizados, un idioma por sitio con su selector de idioma, clonado y entorno de pruebas.

## Descripción

**APG Multisite Suite** convierte los sitios de una red WordPress Multisite en un único proyecto enlazado. Cada función es un módulo que activas cuando lo necesitas, y cada módulo decide qué sitios están enlazados.

### De una web a una red

- Convierte una web en el sitio principal de una red desde *Herramientas → APG Multisite Suite*, con todas sus direcciones como estaban.
- Lista de sitios con el ID y el icono de cada sitio, su tema y sus plugins activos, su último acceso y una marca en los sitios ocultos a los buscadores.
- Elige, sitio a sitio, qué plugins pueden activar sus administradores.

### Medios

- Comparte cada subida con los sitios enlazados sin duplicar el archivo: cada sitio tiene su propio elemento de medios, enlazado a un único archivo en el disco.
- Una columna de la biblioteca de medios muestra los sitios que comparten cada elemento.

### Usuarios

- Quien se une a un sitio se une también a los sitios enlazados, con el perfil que elijas y sin los perfiles que dejes fuera.

### Contenido

- Un idioma por sitio: enlaza cada entrada, página, producto o término con sus traducciones, o duplícalo para traducirlo.
- Traducción automática de los duplicados con los conectores de IA de WordPress 7.0.
- Productos simples de WooCommerce duplicados como traducciones.
- Selector de idioma en los menús, como bloque, widget o shortcode, y etiquetas hreflang.

### Ajustes, clonado y entorno de pruebas

- Copia menús y widgets de un sitio a otros.
- Clona un sitio en uno nuevo, y busca y reemplaza textos en cualquier sitio.
- Una copia de pruebas de un sitio de la red, para probar los cambios antes de hacerlos a mano en producción.
- Exporta un sitio en un paquete e impórtalo como sitio nuevo o sobre uno existente.

### Salir del plugin

- Da a un sitio su propia copia de los archivos compartidos; las traducciones y los usuarios se quedan donde están: desactivar el plugin no hace perder nada.

### Versión Pro

[APG Multisite Suite Pro](https://artprojectgroup.es/tienda/apg-multisite-suite) añade el trabajo en bloque y la sincronización en los dos sentidos: replicación de medios, borrado compartido, sincronización de usuarios en bloque, traducción automática con DeepL, Google, OpenAI, Claude y otros proveedores, el convertidor de WPML y Polylang, tiendas de WooCommerce enlazadas con un stock común, paso a producción del entorno de pruebas, clonado sobre sitios existentes, paquetes de la red y copias de seguridad.

## Instalación

1. Sube el plugin a `/wp-content/plugins/` o instálalo desde *Plugins → Añadir nuevo*.
2. Actívalo en toda la red desde *Administrador de la red → Plugins*. En una web sola, actívalo y usa *Herramientas → APG Multisite Suite* para convertirla en una red.
3. Activa los módulos que necesites en *Administrador de la red → Ajustes → APG Multisite Suite* y elige qué sitios enlaza cada uno.

## Documentación

En [nuestra documentación](https://artprojectgroup.es/documentacion/apg-multisite-suite), con las funciones de la versión Pro marcadas. [En inglés](https://artprojectgroup.com/documentation/apg-multisite-suite).

## Registro de cambios

### 2.1.2

- Corregido: la comprobación de Tareas programadas salía siempre en verde; con WP-Cron desactivado avisa sólo si hay tareas con más de 15 minutos de retraso.

### 2.1.1

- Primera versión pública.
