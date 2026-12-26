# Un subdominio por empresa

Aprobado el 26/12/2026. Solo se activa donde exista `TENANT_URL` (el servidor intelectaerp.com); en los demás, todo sigue igual.

**Para qué:** que cada empresa entre por su propia dirección (`minera-los-andes.intelectaerp.com`), como en gestioncarnica.

**Caminos considerados**
1. Un certificado por empresa, sacado por un script cada minuto (**elegido**: es lo que ya usa gestioncarnica; límite de unas 50 empresas nuevas por semana).
2. Un certificado comodín: sin ese límite, pero el servidor necesitaría acceso al panel del dominio.

**Reglas**
- El subdominio es el nombre corto de la empresa (`tenants.login_slug`). `tenants.subdomain_ready` guarda el que ya abre con su certificado; mientras no coincidan, se usa la dirección general. Así nunca se manda a nadie a una dirección que no carga.
- En el subdominio, `/ingresar`, `/login` y `/clientes` muestran el ingreso con la marca. La consola y la portada se quedan en la dirección general.
- Ingreso general: validada la contraseña, si la empresa ya tiene subdominio se responde a dónde ir (sin sesión). El correo va después de `#`, que no llega a los registros del servidor.
- En el subdominio solo entra una cuenta de esa empresa, y una sesión de otra no sirve ahí.
- Las sesiones abiertas en la dirección general siguen hasta que se cierren.
- Correos y avisos llevan la dirección de la empresa si ya está lista.
- `/e/nombre` lleva al subdominio cuando está listo.
- Al cambiar el nombre corto, el anterior abre hasta que el nuevo esté listo; después se retira.

**Fuera de alcance:** dominios propios de los clientes y el servidor compartido.
