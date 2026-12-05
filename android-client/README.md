# Mis préstamos para clientes (Android)

Esta aplicación abre `https://prestamos.dadtvplay.com/cliente.php` dentro de una app Android. Usa el portal y la base de datos del hosting: los clientes ingresan con su DNI y clave habituales. Permite elegir capturas de Yape o Plin y descargar los comprobantes con la misma sesión. Requiere conexión a Internet; para cambiar las funciones del cliente se actualiza `version-cpanel/cliente.php` en el hosting.

## Compilar un APK de prueba

El APK ya compilado está en `MisPrestamosClientes-prueba.apk`. También puedes abrir `android-client` en Android Studio con JDK 17 y el SDK de Android 35. Ejecuta **Build → Build APK(s)** o `gradlew.bat :app:assembleDebug`. El resultado se genera en `app/build/outputs/apk/debug/app-debug.apk`. El APK de prueba se firma automáticamente con la clave de desarrollo de este equipo y puede instalarse manualmente en un teléfono Android 8.0 o posterior.

Este APK es de prueba. Para publicar una versión definitiva o distribuir actualizaciones a varios clientes, genera y conserva una clave de firma privada fuera de este repositorio; los APK nuevos deben usar la misma firma para instalarse como actualización. No agregues archivos `.jks`, `.keystore`, contraseñas ni `prestamos-config.php` al proyecto.

## Comportamiento

- La app solo carga el portal por HTTPS; los enlaces externos se abren con otras aplicaciones.
- Las capturas se eligen mediante el selector de archivos de Android. No necesita acceso general a fotos o cámara.
- Los comprobantes descargados se guardan en **Descargas**. En Android 8 y 9 se solicita permiso de almacenamiento solo al descargar.
- Las sesiones se mantienen en el WebView de la aplicación. Al cerrar sesión en el portal, se cierra también dentro de la app.
