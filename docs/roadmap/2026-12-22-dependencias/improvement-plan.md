# Plan: librerías a su última versión · 22 de diciembre de 2026

Progreso en [tasks.md](tasks.md), que es el ledger canónico. Encargo del usuario: «revisar la actualización de todas las librerías a la última versión». Se fusiona y se despliega solo con su visto bueno.

## Decisiones

- **Una PR por riesgo:** un lote compatible y una PR por cada salto mayor, encadenadas en este orden: compatible, Inertia 3, Tailwind 4 y herramientas (Pest 5, Symfony 8 y PHP 8.4 como mínimo; TypeScript 7 queda fuera porque `vue-tsc` aún no lo admite).
- **Las versiones salen de las herramientas oficiales** (`composer outdated`, `npm outdated`, PyPI y las publicaciones de cada acción de GitHub), no de memoria.
- **Sin capas de compatibilidad:** el código pasa a la API nueva y se borra la anterior.
- **Passkeys:** el paquete 0.3 convierte cualquier rechazo en un mensaje genérico. Dos acciones propias conservan la causa, que la auditoría de seguridad distingue. Las passkeys ya registradas se validan con su identificador guardado y siguen sirviendo.

## Al desplegar

El despliegue no toca el entorno de Python del Estudio. Después hay que ejecutar `python3 scripts/studio/setup-runtime.py --download-model` y comprobarlo con `--check`.
