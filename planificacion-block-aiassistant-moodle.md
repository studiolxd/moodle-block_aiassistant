# Planificación en curso: bloque Moodle de asistente IA multi-proveedor

> Documento de trabajo para continuar el diseño en Codex.
> No es una especificación cerrada ni definitiva. Recoge decisiones provisionales, ideas, arquitectura propuesta y cuestiones pendientes.

## 1. Contexto del proyecto

La idea inicial parte de una necesidad concreta: integrar en Moodle un asistente conversacional similar a un GPT personalizado, pero utilizando APIs de proveedores de IA en lugar de depender de un GPT que viva dentro de ChatGPT.

La API de OpenAI no permite invocar directamente un GPT personalizado creado en ChatGPT mediante su `g-...` ID. Por tanto, para llevar ese comportamiento a Moodle hay que reproducir sus componentes mediante API:

- instrucciones / prompt;
- modelo;
- documentos de conocimiento;
- herramientas;
- MCP / functions;
- conversación e historial;
- configuración de la experiencia de chat.

Durante la planificación también se valoró ChatKit de OpenAI como interfaz embebida, pero se ha decidido seguir explorando una solución más completa y nativa en Moodle.

La dirección actual es crear un plugin Moodle de tipo **block**.

La primera versión será multi-proveedor desde su lanzamiento. Los tres proveedores
iniciales tendrán soporte de primera clase:

- OpenAI;
- Anthropic;
- Google Gemini.

Ninguno de ellos se considerará una integración secundaria o posterior. El núcleo,
el modelo de datos y los flujos principales deberán validarse con los tres antes de
dar por terminada la primera versión.

### Referencia externa: `block_openai_chat`

El plugin público `block_openai_chat` se utilizará únicamente como referencia para
detectar funcionalidades útiles, decisiones de UX y problemas ya encontrados en
otros chats integrados en Moodle.

Se podrán tomar como inspiración ideas generales como:

- configuración global y por instancia;
- aviso visible cuando las conversaciones se registran;
- reinicio de conversación;
- ampliación del chat fuera del espacio del bloque;
- informes y auditoría;
- control administrativo de los ajustes permitidos por instancia.

No se copiará ni adaptará su código. La implementación será propia, por lo que no se
incorporarán fragmentos, archivos, estilos ni plantillas que requieran atribución al
proyecto de referencia.

---

## 2. Objetivo general provisional

Crear un bloque Moodle reutilizable para incorporar asistentes de IA tanto:

- a nivel de plataforma;
- como a nivel de curso;
- potencialmente también en determinadas páginas o actividades.

Cada instancia del bloque debería poder comportarse como un asistente independiente.

Ejemplos:

```text
Plataforma
└── Asistente general del campus

Curso A
└── Tutor del curso

Curso B
├── Tutor pedagógico
└── Asistente técnico
```

La unidad funcional principal debería ser la **instancia del bloque**, no el curso.

---

## 3. Principio básico de configuración

Se propone una jerarquía:

```text
Configuración global del plugin
        ↓
Valores por defecto
        ↓
Nueva instancia de bloque
        ↓
Configuración particular de esa instancia
```

La configuración global debería definir los valores iniciales o heredables de cada nuevo asistente.

Cada instancia debería poder sobrescribirlos.

No está decidido todavía si todos los valores globales:

1. se copiarán al crear una instancia; o
2. se heredarán dinámicamente.

La opción que parece más interesante es la **herencia dinámica**.

Ejemplo:

```text
Global:
Proveedor = OpenAI
Modelo = modelo X

Bloque A:
Proveedor = heredar
Modelo = heredar

Bloque B:
Proveedor = OpenAI
Modelo = modelo Y
```

Si globalmente cambia X por Z:

```text
Bloque A → Z
Bloque B → Y
```

Esto permite administrar muchas instancias sin tener que editarlas una por una.

---

## 4. Configuración global propuesta

Posible pantalla:

```text
Administración del sitio
→ Plugins
→ Bloques
→ Asistente IA
```

Áreas de configuración:

### Proveedores

- proveedores habilitados;
- credenciales/API keys;
- configuración específica de cada proveedor;
- posible endpoint personalizado;
- posibles límites o políticas.

Ejemplo:

```text
OpenAI
API key: ********

Anthropic
API key: ********

Google
API key: ********
```

Las credenciales deberían almacenarse globalmente y no repetirse normalmente en cada bloque.

### Defaults

- proveedor por defecto;
- modelo por defecto;
- prompt por defecto;
- nombre por defecto;
- mensaje inicial;
- conversation starters;
- herramientas activadas por defecto;
- comportamiento del historial;
- configuración de apariencia;
- límites de uso;
- contexto Moodle incluido por defecto.

---

## 5. Configuración por instancia de bloque

Cada instancia debería poder personalizar, como mínimo:

### General

- nombre del asistente;
- descripción;
- mensaje inicial;
- conversation starters.

### IA

- proveedor;
- modelo;
- instrucciones / prompt;
- parámetros adicionales del modelo cuando proceda.

### Conocimiento

- archivos;
- búsqueda documental / RAG;
- posibles fuentes adicionales.

### Herramientas

- búsqueda en archivos;
- búsqueda web;
- MCP;
- functions;
- herramientas específicas de cada proveedor.

### Contexto Moodle

- curso;
- sección;
- actividad;
- usuario;
- rol;
- posible progreso;
- posibles calificaciones;
- estructura del curso.

### Conversación

- historial;
- retención;
- persistencia;
- posibilidad de reiniciar conversación;
- conversaciones anteriores.

### Apariencia

- nombre visible;
- avatar;
- posición;
- comportamiento del panel/modal;
- posibles ajustes visuales.

---

## 6. Multi-proveedor como requisito de arquitectura

El plugin no debería construirse directamente alrededor de OpenAI.

La intención es soportar distintos proveedores, por ejemplo:

- OpenAI;
- Anthropic;
- Google Gemini;
- Mistral;
- OpenRouter;
- proveedores locales;
- otros futuros.

La propuesta es introducir una capa de abstracción.

Conceptualmente:

```php
interface provider_interface {

    public function get_models(): array;

    public function create_response(
        assistant_config $config,
        conversation $conversation,
        string $message
    ): response;

    public function get_capabilities(): array;
}
```

Posible estructura:

```text
classes/
└── provider/
    ├── provider_interface.php
    ├── provider_manager.php
    ├── openai.php
    ├── anthropic.php
    └── gemini.php
```

El núcleo del bloque no debería saber si una petición utiliza:

- Responses API;
- Messages API;
- Gemini API;
- otro protocolo.

Debería trabajar con una interfaz común.

---

## 7. Modelos

No parece buena idea mantener una lista rígida de modelos en código.

La intención sería que cada proveedor implemente algo como:

```text
get_models()
```

y, cuando sea posible, consulte los modelos disponibles mediante API.

Ese listado debería cachearse en Moodle durante un periodo razonable.

Ejemplo provisional:

```text
Proveedor
[ OpenAI ]

Modelo
[ modelo A ▼ ]
```

También sería útil permitir un modelo manual/personalizado:

```text
Modelo personalizado
[________________]
```

Esto permite soportar modelos nuevos sin esperar una actualización del plugin.

### Pendiente

Hay que definir:

- cuánto tiempo cachear la lista de modelos;
- qué hacer con proveedores sin endpoint de listado;
- cómo gestionar modelos incompatibles con determinadas herramientas;
- cómo representar pricing/context window/capacidades si se quiere mostrar esa información.

---

## 8. Capacidades por proveedor

No todos los proveedores ofrecen las mismas herramientas.

Por tanto, cada adaptador debería declarar sus capacidades.

Ejemplo conceptual:

```json
{
  "file_search": true,
  "web_search": true,
  "mcp": true,
  "vision": true,
  "image_generation": true,
  "code_interpreter": false
}
```

El formulario de configuración debería adaptarse dinámicamente.

Ejemplo:

```text
OpenAI

☑ File Search
☑ Web Search
☑ MCP
☐ Generación de imágenes
```

Otro proveedor podría mostrar menos opciones.

Esto evita acoplar el diseño del plugin a las features de OpenAI.

En la primera versión, la abstracción y la experiencia común deberán probarse con
OpenAI, Anthropic y Google Gemini. Las diferencias inevitables entre sus APIs se
resolverán en cada adaptador y mediante capacidades declaradas, sin introducir
ramas específicas de proveedor en el núcleo.

---

## 9. Prompts e instrucciones

El prompt debería tener como **fuente de verdad Moodle**.

Ejemplo:

```text
Eres el tutor virtual del curso.
Responde prioritariamente según el material proporcionado.
No inventes información que no figure en las fuentes.
...
```

Aunque un proveedor permita:

- prompts persistentes;
- prompt IDs;
- caching;
- plantillas alojadas en la nube;

eso debería ser una optimización interna del adaptador.

El plugin no debería depender de que OpenAI, Anthropic u otro proveedor sea quien almacene el prompt principal.

Así cambiar de proveedor debería ser posible sin perder configuración.

### Prompt caching

En proveedores que lo soporten, se podrá aprovechar caching interno para:

- reducir coste;
- reducir latencia;
- evitar recomputar prefijos repetidos.

Pero esto no debería cambiar el modelo lógico del plugin.

---

## 10. Archivos y conocimiento

Los documentos **no deberían subirse en cada mensaje**.

El flujo deseado es:

```text
Profesor sube documento
        ↓
Moodle File API
        ↓
Archivo original almacenado en Moodle
        ↓
Provider adapter
        ↓
Proveedor lo procesa / indexa
        ↓
Se guardan IDs externos
```

Por ejemplo en OpenAI:

```text
Moodle
   ↓
File
   ↓
Vector Store
   ↓
File Search
```

Posteriormente cada consulta reutiliza ese vector store.

### Moodle como source of truth

Es importante que el archivo original permanezca en Moodle.

No deberíamos almacenar únicamente:

```text
file_abc123
```

de OpenAI.

Porque si se cambia de proveedor:

```text
OpenAI → Anthropic
```

el plugin debe poder volver a cargar los originales desde Moodle.

### Posible tabla

Idea provisional:

```text
block_aiassistant_files

id
blockinstanceid
moodle_file_reference
provider
provider_file_id
provider_store_id
status
timecreated
timemodified
```

Esta estructura aún debe revisarse.

Tal vez sea mejor separar:

- archivo lógico;
- sincronización por proveedor.

Así un mismo archivo pueda estar sincronizado con más de un proveedor.

---

## 11. Vector stores / RAG

Para proveedores que soporten una base de conocimiento persistente:

- se debería crear una vez;
- almacenar su identificador;
- reutilizarlo en cada consulta;
- actualizarlo al añadir/eliminar archivos.

Ejemplo OpenAI:

```text
Bloque 123
↓
vector_store_id = vs_xyz
```

No se suben todos los PDFs en cada turno.

### Pregunta pendiente

Hay que decidir si el almacenamiento remoto se organiza:

- por instancia de bloque;
- por asistente lógico;
- por curso;
- mediante recursos compartidos.

La dirección actual parece ser **por instancia de asistente**, salvo que posteriormente se introduzca una entidad de asistente reutilizable separada del bloque.

---

## 12. ¿Entidad "asistente" separada del bloque?

Esta cuestión sigue abierta.

Actualmente la planificación trata cada instancia del block como el asistente.

Pero podría tener sentido introducir una entidad reusable:

```text
Asistente IA
├── proveedor
├── modelo
├── prompt
├── archivos
├── tools
└── apariencia
```

y después:

```text
Bloque Moodle
→ utiliza Asistente X
```

Esto permitiría reutilizar un asistente en varios cursos sin duplicarlo.

Sin embargo, añade complejidad.

Por ahora no se considera cerrado.

---

## 13. Herramientas

La configuración debería permitir activar/desactivar herramientas.

Posibles categorías:

```text
Herramientas
├── búsqueda documental
├── web search
├── MCP
├── functions
├── ejecución de código
├── generación de imágenes
└── herramientas específicas del proveedor
```

Cada herramienta debe ser declarada como compatible por el proveedor correspondiente.

---

## 14. MCP

MCP debe contemplarse desde el diseño inicial.

El bloque podría permitir uno o varios servidores MCP.

Ejemplo:

```text
MCP SERVERS

MoodleMCP
URL: https://...
Autenticación: ...

CRM
URL: https://...
Autenticación: ...
```

Conceptualmente:

```text
Asistente
├── File Search
├── Web Search
├── MoodleMCP
└── Otros MCP
```

No conviene diseñar MCP como una feature exclusiva de OpenAI.

Debe formar parte de la abstracción de herramientas.

### Pendiente

Definir:

- autenticación MCP;
- OAuth vs tokens;
- almacenamiento de credenciales;
- permisos;
- confirmación de acciones de escritura;
- soporte distinto según proveedor.

---

## 15. Actions / functions

Las Actions de GPTs personalizados no son reutilizables directamente desde la API como objeto GPT.

Su equivalente dentro del plugin serían:

- function calling;
- herramientas declaradas;
- MCP.

Por tanto, al trasladar un GPT personalizado a Moodle, habría que trasladar:

```text
GPT
├── instructions
├── knowledge
├── conversation starters
├── model
└── actions
```

a:

```text
block_aiassistant
├── prompt
├── archivos
├── conversation starters
├── provider/model
└── tools / MCP / functions
```

---

## 16. Contexto de Moodle

Una de las principales ventajas de tener un plugin nativo es poder proporcionar contexto Moodle.

Se propone distinguir dos tipos.

### Contexto automático

Información incorporada al prompt automáticamente:

```text
Curso: Manipulador de alimentos
Rol: estudiante
Sección actual: Higiene personal
Actividad actual: Lavado de manos
```

Opciones configurables:

- nombre del curso;
- resumen del curso;
- sección actual;
- actividad actual;
- nombre del usuario;
- rol.

### Datos obtenidos mediante tools

Información que no conviene meter siempre en el prompt:

- notas;
- progreso;
- entregas;
- fechas;
- actividades;
- contenidos del curso;
- usuarios;
- informes.

Ejemplo:

```text
Alumno:
"¿Qué actividades me quedan?"

→ tool/MCP
→ consulta Moodle
→ devuelve solo lo necesario
```

Esto evita inflar contexto y costes.

---

## 17. Conversaciones

Se quiere soportar conversación persistente.

Posible modelo:

```text
block_aiassistant_conversations

id
userid
blockinstanceid
contextid
courseid
provider
provider_conversation_id
timecreated
timemodified
```

Posibles opciones por instancia:

```text
Memoria
● Mantener conversación
○ Cada mensaje independiente

☑ Mostrar conversaciones anteriores

Retención
[ 30 días ]
```

### Source of truth

Aún hay que decidir cuánto historial debe guardarse también localmente en Moodle.

Opciones:

1. solo IDs remotos;
2. historial completo en Moodle;
3. sistema híbrido.

Guardar el historial local da:

- auditoría;
- independencia de proveedor;
- estadísticas;
- migración;
- moderación.

Pero también introduce:

- almacenamiento;
- privacidad;
- retención;
- GDPR;
- borrado.

Debe estudiarse.

---

## 18. ChatKit

Se valoró ChatKit como UI embebida.

Arquitectura posible:

```text
Moodle
↓
plugin
↓
ChatKit
↓
OpenAI-hosted agent
```

Ventajas:

- UI de chat ya resuelta;
- streaming;
- threads;
- componentes;
- menos frontend propio.

Sin embargo, al convertirse el proyecto en:

- multi-proveedor;
- profundamente integrado en Moodle;
- potencialmente basado en MCP;
- con configuración propia;

ChatKit ya no parece necesariamente la capa central.

Puede seguir siendo:

- una opción futura;
- una implementación de UI concreta;
- una integración solo disponible para OpenAI.

Pero la arquitectura del plugin no debería depender de ChatKit.

---

## 19. Interfaz del bloque

La conversación no debería necesariamente vivir entera dentro del espacio estrecho del bloque.

Se propone que el block actúe como launcher.

Ejemplo:

```text
┌─────────────────────────┐
│ 🤖 Tutor IA             │
│                         │
│ ¿Tienes alguna duda?    │
│                         │
│ [ Hablar con el tutor ] │
└─────────────────────────┘
```

Al pulsar:

```text
                         ┌─────────────────────┐
                         │ Tutor IA        ×   │
                         │                     │
                         │ Hola, ¿qué duda     │
                         │ tienes?             │
                         │                     │
                         │ [Escribe...]    ➤   │
                         └─────────────────────┘
```

Alternativas:

- panel lateral;
- modal;
- popup;
- drawer;
- chat completo dentro del bloque;
- página independiente.

Pendiente definir UX.

---

## 20. Ámbitos del bloque

Se quiere utilizar tanto a nivel de plataforma como de curso.

Posibles formatos:

```text
site-index       ✅
course-view      ✅
mod              ✅
my               ✅ posible
admin            ❌ inicialmente
```

### Asistente de plataforma

Ejemplos:

- ayuda con navegación;
- preguntas frecuentes;
- encontrar cursos;
- soporte general.

### Asistente de curso

Ejemplos:

- explicar contenidos;
- consultar documentación;
- resolver dudas;
- consultar actividades/progreso mediante tools.

El mismo plugin debe poder funcionar en ambos contextos.

---

## 21. API keys y credenciales

Las claves de proveedor deberían gestionarse globalmente.

No debería ser habitual que cada profesor introduzca su propia API key.

Ejemplo:

```text
Administrador:
OpenAI API key
Anthropic API key
Google API key
```

Luego cada bloque elige proveedor/modelo.

Más adelante podría plantearse:

- credenciales por tenant;
- credenciales por categoría;
- BYOK;
- cuentas de proveedor distintas;
- límites por instancia.

Pero no es prioridad inicial.

---

## 22. Límites y control de uso

Todavía no se ha desarrollado esta parte, pero conviene contemplarla.

Posibles controles:

- máximo de mensajes;
- máximo de tokens;
- coste mensual;
- límites por usuario;
- límites por curso;
- rate limits;
- proveedores permitidos;
- modelos permitidos.

También puede ser útil registrar:

- tokens input;
- tokens output;
- coste estimado;
- latencia;
- proveedor;
- modelo;
- herramienta utilizada.

---

## 23. Seguridad y permisos

Tema aún por diseñar.

Principios preliminares:

- respetar capabilities de Moodle;
- profesores configuran asistentes solo donde tengan permiso;
- API keys nunca llegan al navegador;
- credenciales MCP protegidas;
- acciones de escritura especialmente controladas;
- validar contexto y permisos en cada tool call.

Debe evitarse confiar en:

```text
courseid enviado por JS
userid enviado por JS
role enviado por JS
```

El backend Moodle debe resolverlos desde la sesión autenticada.

---

## 24. Arquitectura preliminar

Esquema conceptual:

```text
block_aiassistant
│
├── Global settings
│
├── Block instance config
│
├── Provider manager
│   ├── OpenAI adapter
│   ├── Anthropic adapter
│   ├── Google Gemini adapter
│   └── ...
│
├── Tool manager
│   ├── File Search
│   ├── Web Search
│   ├── MCP
│   └── Functions
│
├── Knowledge manager
│   ├── Moodle files
│   ├── Remote files
│   └── Remote vector stores
│
├── Conversation manager
│
├── Moodle context provider
│
└── UI / frontend
```

---

## 25. Flujo provisional de una consulta

```text
Usuario escribe mensaje
        ↓
Frontend del block
        ↓
Endpoint Moodle
        ↓
require_login()
capabilities
context
        ↓
Cargar config de instancia
        ↓
Resolver valores heredados/globales
        ↓
Provider manager
        ↓
Adaptador correspondiente
        ↓
Construir request
        ├── prompt
        ├── modelo
        ├── conversación
        ├── conocimiento
        ├── tools
        └── contexto Moodle
        ↓
API proveedor
        ↓
tools si son necesarias
        ↓
respuesta
        ↓
streaming/UI
```

---

## 26. Flujo provisional al subir archivos

```text
Profesor sube archivo
        ↓
Moodle File API
        ↓
Guardar original
        ↓
Knowledge manager
        ↓
Proveedor seleccionado
        ↓
Subir/indexar
        ↓
Guardar IDs externos
        ↓
Marcar sincronización OK
```

Si cambia proveedor:

```text
Archivos originales Moodle
        ↓
nuevo provider adapter
        ↓
nueva sincronización
```

---

## 27. Posible organización del plugin

No es definitiva.

```text
blocks/aiassistant/
│
├── block_aiassistant.php
├── settings.php
├── edit_form.php
├── version.php
│
├── classes/
│   ├── provider/
│   │   ├── provider_interface.php
│   │   ├── provider_manager.php
│   │   ├── openai.php
│   │   ├── anthropic.php
│   │   └── gemini.php
│   │
│   ├── tool/
│   ├── knowledge/
│   ├── conversation/
│   └── context/
│
├── db/
│   ├── install.xml
│   ├── access.php
│   └── services.php
│
├── amd/
│   └── src/
│       └── chat.js
│
└── templates/
```

Debe revisarse siguiendo convenciones Moodle actuales.

---

## 28. Qué se quiere replicar de un GPT personalizado

Como referencia funcional, un GPT suele aportar:

| GPT personalizado | Equivalente en plugin |
|---|---|
| Nombre | Nombre del asistente |
| Descripción | Descripción |
| Instructions | Prompt |
| Conversation starters | Preguntas sugeridas |
| Knowledge | Archivos/RAG |
| Modelo | Provider + model |
| Capabilities | Tools |
| Actions | Functions/MCP |
| Web browsing | Web Search |
| Code Interpreter | Tool equivalente |
| Image generation | Tool equivalente |
| Conversación | Conversation manager |
| UI ChatGPT | UI propia/ChatKit opcional |

La intención es poder reproducir prácticamente esa configuración, pero sin depender del objeto GPT de ChatGPT.

---

## 29. Aspectos que NO se consideran cerrados

Esta planificación sigue abierta.

Hay que decidir, entre otras cosas:

### Modelo conceptual

- ¿block instance = assistant?
- ¿o crear entidad `assistant` independiente y reutilizable?

### Herencia

- ¿copiar defaults o herencia dinámica?
- ¿qué campos permiten override?

### Archivos

- modelo de tablas;
- sincronización multi-provider;
- eliminación;
- actualización;
- estados;
- versiones.

### Conversaciones

- historial local vs remoto;
- retención;
- exportación;
- borrado;
- GDPR.

### UI

- modal;
- drawer;
- panel;
- ChatKit;
- frontend propio.

### Proveedores

- cuáles soportar inicialmente;
- interfaz exacta;
- fallback;
- errores;
- streaming unificado.

### Tools

- interfaz común;
- capabilities;
- MCP;
- functions;
- confirmaciones;
- permisos.

### Modelos

- listado remoto;
- cache;
- modelos manuales;
- metadata;
- pricing.

### Costes

- logging;
- presupuestos;
- cuotas;
- reporting.

### Seguridad

- capabilities;
- credenciales;
- actions de escritura;
- aislamiento por usuario/curso.

---

## 30. Primera fase posible

Sin considerarlo un roadmap definitivo, una primera versión podría centrarse en:

```text
block_aiassistant

✓ configuración global
✓ configuración por instancia
✓ provider interface desde el primer día
✓ OpenAI, Anthropic y Google Gemini como proveedores iniciales
✓ flujos principales verificados con los tres proveedores
✓ selección de modelo
✓ prompt
✓ archivos y búsqueda documental mediante la capacidad equivalente de cada proveedor
✓ chat con streaming
✓ conversación persistente básica
✓ contexto de curso
✓ UI básica
```

Posteriormente:

```text
+ Web Search
+ MCP
+ funciones Moodle
+ métricas/costes
+ herramientas avanzadas
+ ChatKit opcional
```

La prioridad arquitectónica es que **ninguno de los tres proveedores iniciales
defina por sí solo el núcleo**. La primera versión no estará completa mientras un
flujo común dependa exclusivamente de conceptos o identificadores de OpenAI,
Anthropic o Gemini.

---

## 31. Principios que parecen importantes hasta ahora

1. **Moodle debe ser la fuente de verdad de la configuración.**
2. **Los archivos originales deben permanecer en Moodle.**
3. **El plugin no debe depender internamente de OpenAI.**
4. **Debe existir una capa de providers desde el inicio.**
5. **Las capacidades/tools deben depender del proveedor.**
6. **Los documentos persistentes no se reenvían en cada consulta.**
7. **El contexto Moodle debe separarse entre contexto automático y tools bajo demanda.**
8. **Las credenciales deben permanecer en backend.**
9. **Cada instancia debe poder personalizarse.**
10. **Los defaults globales deben permitir administración centralizada.**
11. **MCP debe contemplarse como concepto transversal, no como feature exclusiva de OpenAI.**
12. **La UI puede evolucionar sin condicionar el núcleo.**

---

## 32. Punto de continuación sugerido para Codex

Antes de comenzar a implementar, continuar refinando principalmente:

1. modelo de datos;
2. estrategia global vs instance overrides;
3. `provider_interface`;
4. modelo de capabilities;
5. modelo de tools;
6. almacenamiento y sincronización de archivos;
7. persistencia de conversaciones;
8. seguridad/capabilities Moodle;
9. UX del bloque;
10. primera versión mínima a implementar.

La intención de este documento es servir como contexto de diseño. Codex debería tratar estas ideas como **hipótesis y decisiones provisionales**, plantear alternativas cuando encuentre problemas y evitar interpretar el contenido como requisitos inmutables.

---

## 33. Decisiones consolidadas y propuestas de diseño

Esta sección recoge las decisiones posteriores a la redacción inicial. Cuando exista
una contradicción con apartados anteriores, prevalece esta sección.

### 33.1 Compatibilidad Moodle

Objetivo inicial:

```text
Moodle 4.5 LTS → Moodle 5.2
```

No se ha identificado por ahora un bloqueo que obligue a abandonar Moodle 4.5. La
implementación deberá:

- declarar Moodle 4.5 como versión mínima provisional;
- evitar APIs introducidas después de 4.5 o aislarlas mediante comprobaciones de versión;
- ser compatible con PHP 8.1 y con las versiones de PHP aceptadas por Moodle 5.2;
- utilizar clases Bootstrap 5 compatibles con el bridge incluido en Moodle 4.5;
- evitar dependencias directas de los plugins JavaScript de Bootstrap cuando exista
  una API equivalente de Moodle;
- probarse al menos contra Moodle 4.5 y 5.2, con comprobaciones adicionales en 5.0
  y 5.1.

Si un spike técnico demuestra un bloqueo real e insalvable, la versión mínima se
subirá a la primera versión que lo resuelva.

### 33.2 Asistente y colocación

Se confirma que habrá una entidad interna `assistant`, aunque se instalará una sola
extensión: `block_aiassistant`.

```text
assistant = comportamiento y recursos reutilizables
placement/block instance = lugar y presentación concreta
```

Cada asistente tendrá un `contextid` propietario, que podrá ser de sistema,
categoría o curso. Cuando se cree desde una nueva instancia de bloque, el contexto
propietario propuesto por defecto será el contexto padre de esa colocación. El
usuario podrá seleccionar también un asistente existente que sea visible y
reutilizable desde ese contexto.

Una instancia podrá:

- crear un asistente nuevo;
- seleccionar un asistente existente;
- sobrescribir todos los ajustes funcionales del asistente;
- habilitar o deshabilitar herramientas para esa colocación;
- mantener conversaciones independientes de las demás colocaciones.

No serán sobrescribibles desde una instancia:

- credenciales y secretos;
- límites máximos impuestos globalmente;
- proveedores o herramientas prohibidos por el administrador;
- políticas de seguridad y retención obligatorias.

Eliminar un bloque eliminará su colocación, pero no eliminará automáticamente el
asistente reutilizable. El asistente solo se eliminará mediante una acción explícita.
Si todavía tiene colocaciones, la eliminación exigirá retirarlas o confirmar una
eliminación en cascada. La limpieza de recursos remotos se ejecutará de forma
asíncrona y auditable.

### 33.3 Herencia explícita

La configuración efectiva seguirá tres capas:

```text
global → assistant → placement
```

Cada campo sobrescribible tendrá un modo explícito:

```text
heredar/default
valor propio
desactivado, cuando el tipo de campo lo permita
```

Un valor vacío no representará por sí solo la herencia. Para booleanos se utilizará
un estado ternario (`inherit`, `enabled`, `disabled`). Para textos deberá ser posible
distinguir entre heredar y establecer deliberadamente una cadena vacía.

### 33.4 Alcance obligatorio de la primera versión

OpenAI, Anthropic y Google Gemini deberán ofrecer en la v1:

- chat;
- streaming;
- instrucciones;
- selección de modelo;
- historial persistente;
- archivos;
- búsqueda documental;
- entrada de imágenes/visión;
- métricas de uso, coste y latencia.

La paridad se define por el resultado funcional, no porque los tres proveedores
utilicen el mismo mecanismo interno. Las diferencias se expresarán mediante
capabilities por modelo y adaptadores, nunca mediante condicionales de proveedor en
el núcleo.

### 33.5 Integración con proveedores

La primera versión utilizará directamente las APIs de OpenAI, Anthropic y Gemini.
`core_ai` de Moodle no será el núcleo de la integración ni un requisito. Podrá
estudiarse posteriormente como un adaptador adicional.

El plugin admitirá varias conexiones nominadas por proveedor, no una única
credencial global. Cada conexión mantendrá separadas sus credenciales, políticas,
estado y datos de facturación. Los asistentes seleccionarán una conexión autorizada
sin poder leer ni exportar sus secretos. Las conexiones disponibles podrán
restringirse por contexto y capability.

No habrá fallback automático entre proveedores. Un error de OpenAI, Anthropic o
Gemini nunca autorizará a enviar la conversación o los documentos a otro tercero. Se
podrá configurar un modelo o conexión alternativa del mismo proveedor, siempre de
forma explícita. Cambiar a otro proveedor requerirá una acción consciente y las
comprobaciones de privacidad y disponibilidad correspondientes.

### 33.6 Contrato de proveedores propuesto

Se recomienda evitar una única interfaz monolítica. El contrato se dividirá por
responsabilidad:

```text
provider_interface
├── identity/configuration
├── list_models()
├── get_capabilities(model)
└── health_check()

chat_provider_interface
├── create_response(request)
└── stream_response(request)

knowledge_provider_interface
├── ensure_store()
├── sync_document()
├── delete_document()
└── get_sync_status()
```

El orquestador, no el adaptador, controlará el bucle de tools. El adaptador traducirá
entre objetos normalizados y el protocolo de cada proveedor.

Objetos comunes mínimos:

```text
chat_request
├── model
├── instructions
├── messages/content blocks
├── images/attachments
├── knowledge references
├── tool definitions
├── generation parameters
└── metadata

provider_response
├── normalized content blocks
├── citations
├── tool calls
├── finish reason
├── usage
├── remote identifiers
└── provider metadata
```

Eventos normalizados de streaming recomendados:

```text
response.started
content.started
text.delta
citation.added
tool_call.started
tool_call.arguments.delta
tool_call.ready
usage.updated
content.completed
response.completed
response.cancelled
response.failed
```

Cada evento incluirá `runid`, número de secuencia y timestamp. Los adaptadores
tolerarán eventos desconocidos del proveedor y conservarán el tipo original solo
para diagnóstico. La respuesta final se podrá reconstruir a partir de los eventos y
tendrá el mismo formato que una respuesta no transmitida.

Las capabilities deberán resolverse por modelo, no solo por proveedor, y admitir
metadata además de booleanos:

```text
chat.streaming
input.image + formatos/límites
knowledge.native_search
tools.function_calling
tools.parallel_calls
usage.input_tokens/output_tokens/cached_tokens
limits.context_window/max_output
```

Esta propuesta queda pendiente de validación mediante contract tests contra los
tres proveedores.

### 33.7 Archivos y RAG: propuesta

Moodle File API conservará siempre el original. Se separarán:

```text
documento lógico
├── versión y hash del original Moodle
├── extracción/chunks
└── sincronizaciones o índices externos
```

Recomendaciones:

1. Crear una base de conocimiento base por asistente y, cuando una colocación añada
   documentos propios, una base overlay de esa colocación.
2. Consultar base + overlay sin duplicar todos los documentos compartidos.
3. Usar SHA-256 para detectar versiones y evitar subidas duplicadas.
4. Ejecutar extracción, subida e indexación mediante tareas ad hoc.
5. Utilizar estados explícitos: `pending`, `processing`, `ready`, `stale`, `failed`,
   `deleting`.
6. Conservar reintentos, último error, contador de intentos y próxima ejecución.
7. Aplicar un límite global configurable y el límite más restrictivo del proveedor.
8. Empezar con un conjunto común conservador de documentos e imágenes y ampliar
   formatos mediante capabilities.
9. Conservar citas normalizadas con documento, versión, página y fragmento cuando el
   proveedor entregue esa información.

OpenAI y Gemini ofrecen índices/búsqueda documental persistente nativa. Anthropic
permite reutilizar archivos, pero no proporciona actualmente un modelo propio de
embeddings ni un vector store equivalente. Para garantizar búsqueda documental con
Anthropic se propone una capa de retrieval portable:

```text
extractor Moodle
→ chunker común
→ embedding_provider_interface
→ vector backend intercambiable
→ resultados normalizados con citas
→ Claude Messages API
```

La v1 no dependerá de Qdrant ni de otra base vectorial externa. Una parte importante
de las instalaciones Moodle solo puede instalar plugins y no puede desplegar ni
administrar servicios adicionales en el servidor. Por ello, el plugin incluirá un
backend vectorial propio, portable entre las bases de datos soportadas por Moodle,
con búsqueda exacta y límites de tamaño seguros. Un spike en MySQL/MariaDB y
PostgreSQL determinará los límites definitivos. Al alcanzarlos se impedirá nueva
indexación con un mensaje explícito; nunca se degradará silenciosamente la calidad de
búsqueda.

Qdrant se ofrecerá como backend vectorial externo opcional. Una instalación que ya
disponga de Qdrant Cloud o de una instancia accesible podrá configurar desde el
plugin el endpoint y sus credenciales. Una vez superada una prueba de conexión y
seleccionado explícitamente como backend activo, el RAG portable almacenará y buscará
sus vectores en Qdrant en lugar de hacerlo en la base de datos Moodle. No instalará
Qdrant, no modificará el servidor y no será necesario para el funcionamiento normal
del plugin.

La configuración distinguirá dos conceptos que no son intercambiables:

```text
proveedor/motor de conocimiento
├── nativo de OpenAI
├── nativo de Gemini
└── RAG portable del plugin
    ├── proveedor de embeddings: OpenAI
    ├── proveedor de embeddings: Gemini
    └── proveedor de embeddings: Voyage AI

almacenamiento vectorial del RAG portable
├── base de datos Moodle (predeterminado)
└── Qdrant externo (opcional)
```

Voyage AI genera embeddings, mientras que Qdrant sería solamente un almacén y motor
de búsqueda vectorial; por tanto, unas credenciales de Qdrant no sustituirían las de
Voyage, OpenAI o Gemini. La elección del almacén vectorial y la del proveedor de
embeddings serán independientes.

Los parámetros de Qdrant serán exclusivamente globales y administrables por usuarios
con `managecredentials`. Como mínimo incluirán URL HTTPS, API key, prefijo o nombre de
colección, timeout y verificación TLS, además de una acción para probar la conexión.
La API key se almacenará mediante los mecanismos de configuración sensible de Moodle
y nunca se expondrá al navegador, asistentes, colocaciones, backups o logs.

No bastará con rellenar parcialmente los campos para cambiar el backend. El
administrador deberá guardar una configuración válida y seleccionar Qdrant
explícitamente. Si Qdrant deja de responder, el plugin marcará el conocimiento como
temporalmente no disponible; no hará fallback silencioso a Moodle porque dividiría
los índices y produciría resultados incoherentes.

El administrador podrá seleccionar explícitamente el motor RAG y el proveedor de
embeddings, con independencia del proveedor de chat. Por ejemplo:

```text
chat Anthropic + embeddings Voyage + almacenamiento Moodle
chat Anthropic + embeddings OpenAI + almacenamiento Moodle
chat OpenAI + embeddings Gemini + almacenamiento Moodle
chat Anthropic + embeddings Voyage + almacenamiento Qdrant
chat Gemini + File Search nativo de Gemini
```

Valores predeterminados de la v1:

```text
chat OpenAI    → RAG portable + embeddings OpenAI
chat Gemini    → RAG portable + embeddings Gemini
chat Anthropic → RAG portable + embeddings Voyage AI

almacenamiento → Moodle, salvo que Qdrant esté configurado, validado y seleccionado
```

Los motores File Search nativos de OpenAI y Gemini estarán disponibles como elección
explícita, pero no serán el valor predeterminado. Si no existe una conexión Voyage
para Anthropic, el administrador deberá elegir OpenAI o Gemini como proveedor de
embeddings antes de activar su base de conocimiento.

No se hará depender silenciosamente una conversación de otro proveedor: la UI y la
política de privacidad mostrarán qué servicios procesan el chat, los documentos y
los embeddings. Cambiar el modelo o proveedor de embeddings exigirá crear un índice
nuevo, porque no se mezclarán vectores de espacios incompatibles.

Cambiar entre Moodle y Qdrant requerirá reindexar los documentos en el backend de
destino. El backend anterior se conservará hasta que el nuevo esté listo y después se
retirará conforme a la política de limpieza. Los originales nunca se migrarán desde
el índice: se regenerarán siempre desde Moodle File API.

Se distinguirán dos clases de archivo:

- los adjuntos de una conversación se enviarán al modelo cuando este admita ese tipo
  de entrada y no necesitarán RAG ni credenciales de embeddings;
- los documentos incorporados a la base de conocimiento requerirán un motor RAG
  operativo.

Anthropic podrá utilizar adjuntos compatibles sin Voyage. Para activar la base de
conocimiento con Anthropic será obligatorio configurar el RAG portable y credenciales
de OpenAI, Gemini o Voyage para embeddings. La opción recomendada por defecto en ese
caso será Voyage, pero el administrador podrá elegir cualquiera de los proveedores
de embeddings habilitados. El formulario impedirá subir documentos de conocimiento
si falta esta configuración y explicará exactamente qué credencial es necesaria.

El cambio de proveedor seguirá este flujo:

```text
solicitar cambio
→ preparar/sincronizar el nuevo índice
→ validar que está ready
→ activar nuevo proveedor
→ retirar recursos anteriores según política
```

No se destruirá el índice anterior antes de que el nuevo esté operativo.

### 33.8 Conversaciones

Moodle almacenará el historial completo en formato normalizado. Habrá múltiples
conversaciones por usuario y colocación, con título, estado y timestamps.

- las conversaciones pertenecerán a una instancia/placement;
- se almacenarán mensajes de usuario, asistente, sistema visible y tools;
- los IDs remotos serán auxiliares, nunca la fuente de verdad;
- el usuario podrá iniciar, renombrar, archivar y eliminar sus conversaciones;
- la retención será configurable, limitada por una política global;
- los invitados estarán deshabilitados por defecto y, si se habilitan, utilizarán
  conversaciones efímeras sin identidad persistente.

### 33.9 Contexto Moodle opcional

Cada asistente/colocación podrá funcionar en uno de estos modos:

```text
chat puro
contexto automático de Moodle
tools Moodle bajo demanda
contexto automático + tools
```

Cada dato automático será activable por separado. Las tools para progreso,
calificaciones, entregas, contenidos o participantes tendrán sus propias capabilities
y comprobarán siempre los permisos reales del usuario en el backend.

El alcance de tools de la v1 queda limitado a:

- información general y contenidos accesibles del curso;
- calendario y fechas;
- progreso propio del usuario;
- calificaciones propias del usuario;
- entregas propias del usuario;
- participantes que el usuario tenga permiso de consultar en Moodle;
- búsqueda web.

Las tools nunca ampliarán los permisos que el usuario ya tenga en Moodle. Las tools
marcadas como propias resolverán el usuario desde la sesión y no aceptarán un
`userid` arbitrario enviado por el navegador o propuesto por el modelo. La consulta
de participantes respetará las capabilities y restricciones de visibilidad de
Moodle.

Quedan fuera de la v1, aunque la arquitectura permita incorporarlas posteriormente:

- tools Moodle de escritura;
- servidores MCP externos de propósito general;
- generación de imágenes;
- ejecución de código;
- acceso mediante tools a progreso, calificaciones o entregas de otros usuarios.

La búsqueda web utilizará la capacidad del modelo o proveedor seleccionado cuando
esté disponible. Su activación será explícita por asistente o colocación, se declarará
como tratamiento externo cuando corresponda y estará sujeta a límites de coste.

### 33.10 Capabilities propuestas

No se añadirá una lista paralela de roles en la configuración. Moodle ya permite
definir roles, asignarlos a usuarios concretos en un contexto y sobrescribir permisos.
El plugin ofrecerá valores por defecto razonables y enlaces de ayuda hacia la gestión
de roles.

Capabilities iniciales propuestas:

```text
block/aiassistant:use
block/aiassistant:addinstance
block/aiassistant:myaddinstance
block/aiassistant:createassistant
block/aiassistant:manageassistant
block/aiassistant:manageknowledge
block/aiassistant:selectprovider
block/aiassistant:managetools
block/aiassistant:viewownconversations
block/aiassistant:viewallconversations
block/aiassistant:viewusage
block/aiassistant:managebudgets
block/aiassistant:executereadtools
block/aiassistant:managecredentials
```

`block/aiassistant:executewritetools` queda reservado para una versión posterior y no
se declarará mientras la v1 no incluya tools con efectos de escritura.

Defaults recomendados:

- manager: todas;
- profesor editor: usar, añadir, crear y administrar asistentes dentro de sus cursos,
  gestionar conocimiento y tools de lectura;
- profesor no editor: usar, sin configuración por defecto;
- estudiante y usuario autenticado: usar y administrar sus conversaciones cuando el
  bloque sea visible y el contexto sea accesible;
- invitado: denegado por defecto;
- acceso a conversaciones ajenas, credenciales, presupuestos y tools de escritura:
  solo roles autorizados explícitamente.

La propiedad del asistente (`createdby`) podrá conceder ciertas operaciones, pero
nunca sustituirá una comprobación de capability en su contexto propietario.

### 33.11 UX propuesta

El modo de presentación podrá heredarse o elegirse por colocación:

```text
inline dentro del bloque
drawer/panel lateral
modal
ventana flotante
página completa
```

La v1 incluirá los cinco modos de presentación. Todos utilizarán el mismo componente
de chat y el mismo estado; solo cambiará el contenedor y el comportamiento de
apertura. El formulario permitirá heredar el modo global o elegir uno propio para la
colocación.

Principios de implementación:

- Mustache para todo el marcado y templates pequeños con contrato documentado;
- overrides estándar desde el tema para todos los templates públicos;
- Bootstrap y componentes core de Moodle;
- CSS mínimo, completamente namespaced bajo `.block_aiassistant`;
- variables CSS para los tokens visuales configurables;
- ninguna regla inline generada por configuración salvo valores estrictamente
  saneados;
- ninguna dependencia de IDs DOM globales;
- raíz independiente por instancia con `data-instance-id`;
- controladores AMD instanciables, sin estado global compartido;
- texto recibido por streaming insertado como texto, no como HTML sin sanear;
- renderizado final seguro de Markdown mediante las APIs de Moodle.

La experiencia incluirá:

- historial y cambio de conversación;
- conversation starters;
- subida y estado de archivos;
- botón de detener mediante cancelación de la petición;
- estados de conexión, sincronización, cuota y error;
- indicador visible de almacenamiento y proveedor;
- gestión correcta de foco, teclado, `aria-live` y reducción de movimiento;
- diseño responsive y pruebas con varios bloques en la misma página.

### 33.12 Límites, métricas y costes

La v1 incluirá:

- límites por usuario, curso, asistente e instalación;
- rate limiting;
- presupuestos;
- tokens de entrada, salida y caché cuando estén disponibles;
- coste estimado;
- latencia total y tiempo hasta el primer token;
- proveedor, modelo y tools utilizados;
- informes administrativos.

Se guardará el uso bruto por ejecución y un snapshot de la tarifa utilizada para
calcular el coste. Las tarifas no se codificarán como una verdad permanente: tendrán
fecha, moneda y versión, y podrán actualizarse sin alterar costes históricos. Los
límites máximos globales no podrán aumentarse desde un asistente o colocación.

Todos los valores de persistencia y límites se configurarán desde las páginas de
administración del plugin. Se proporcionarán valores iniciales, pero no quedarán
codificados como políticas inmutables. Como mínimo serán configurables:

- retención de conversaciones, uso detallado, auditoría y errores técnicos;
- política de conversaciones de invitados;
- tamaño por archivo, número de archivos y almacenamiento por asistente;
- número máximo de chunks del backend vectorial Moodle;
- límites de peticiones por intervalo y día;
- concurrencia por usuario y curso;
- tokens máximos de salida, timeout y reintentos;
- límites de iteraciones y llamadas de tools;
- presupuestos, umbrales de aviso y comportamiento al agotarse.

Los ajustes seguirán la herencia `global → assistant → placement`. Los niveles
inferiores podrán reducir un máximo global, pero nunca superarlo. La interfaz deberá
mostrar el valor efectivo, de dónde procede y el límite global aplicable. Una tarea
programada ejecutará las políticas de purga y dejará registro auditable del resultado.

### 33.13 Backup, restore y duplicación

Moodle no incluirá automáticamente las tablas propias del plugin. Se implementará
`backup/moodle2` y restauración específica.

Política propuesta:

- incluir colocaciones cuando se incluyan bloques en el backup;
- clonar asistentes cuyo contexto propietario sea el curso duplicado;
- conservar la referencia a asistentes compartidos de sistema/categoría en una
  duplicación dentro del mismo sitio;
- incluir una instantánea portable cuando el backup pueda restaurarse en otro sitio;
- copiar archivos y configuración funcional;
- no copiar conversaciones, mensajes, logs de uso ni costes;
- no copiar credenciales ni secretos;
- no copiar IDs remotos de archivos, índices o conversaciones;
- recrear los recursos remotos desde los originales Moodle mediante tareas ad hoc;
- dejar el asistente restaurado como `pending_configuration` si falta el proveedor,
  modelo, credencial o tool necesaria, ofreciendo al administrador un flujo de remapeo.

La pantalla de backup deberá permitir incluir o excluir asistentes y archivos. Las
conversaciones permanecerán siempre excluidas en la primera versión.

Esta política queda confirmada para la v1.

### 33.14 Privacidad y seguridad

Propuesta mínima obligatoria:

- implementar Privacy API para metadata, exportación y borrado;
- declarar todos los destinos externos y categorías de datos enviadas;
- mostrar un aviso claro de proveedor, almacenamiento y uso de datos antes del primer
  uso cuando corresponda;
- permitir políticas globales de retención y purga mediante tarea programada;
- aplicar `require_login`, `require_capability`, validación de contexto y sesskey en
  todos los endpoints aplicables;
- no confiar en `userid`, `courseid`, rol, historial, configuración o permisos enviados
  por JavaScript;
- validar que cada bloque, asistente, conversación y archivo pertenece al contexto
  accesible por el usuario;
- tratar la salida del modelo y el contenido documental como datos no confiables;
- sanear el HTML final y no insertar deltas mediante `innerHTML`;
- minimizar nombres, IDs y metadata enviados al proveedor;
- mantener credenciales exclusivamente en backend y nunca incluirlas en logs;
- analizar archivos con los mecanismos antivirus de Moodle cuando estén disponibles;
- registrar cambios de configuración, llamadas sensibles y decisiones de aprobación.

Protección frente a prompt injection y tools:

- separar instrucciones, conversación, resultados RAG y resultados de tools en
  bloques estructurados;
- marcar el contenido recuperado como datos, no instrucciones;
- mantener allowlists de tools por asistente y colocación;
- validar argumentos con esquemas y volver a comprobar permisos en cada ejecución;
- ejecutar automáticamente solo tools de lectura expresamente permitidas;
- exigir capability específica y confirmación del usuario para escrituras;
- utilizar claves de idempotencia y auditoría para acciones con efectos;
- limitar iteraciones, llamadas paralelas, tiempo y volumen de resultados;
- proteger endpoints MCP frente a SSRF y restringir su configuración a usuarios
  autorizados.

El acceso de profesores a conversaciones de estudiantes estará denegado por defecto.
Requerirá `viewallconversations`, finalidad informada y quedará auditado. Los informes
agregados de uso no necesitarán exponer el contenido de las conversaciones.

El aviso de privacidad será versionado y configurable. El administrador podrá exigir
aceptación expresa antes del primer uso, globalmente o para conexiones/proveedores
concretos; cuando se exija, se registrarán usuario, versión, alcance y fecha. Un
cambio material del aviso invalidará las aceptaciones afectadas. La moderación
automática podrá configurarse por conexión o asistente cuando el proveedor ofrezca
una capacidad adecuada, pero nunca sustituirá los permisos y controles de Moodle.

### 33.15 Decisiones pendientes de investigación

Queda decidido para la v1:

1. no exigir Qdrant ni otro servicio vectorial externo;
2. incluir un backend vectorial portable almacenado en Moodle, sujeto a un spike de
   rendimiento y a límites configurables;
3. permitir Qdrant como backend opcional cuando el administrador aporte una
   configuración externa válida y lo seleccione explícitamente;
4. separar el proveedor de chat, el motor de conocimiento y el proveedor de
   embeddings;
5. permitir OpenAI, Gemini y Voyage AI como proveedores de embeddings del RAG
   portable;
6. exigir un proveedor de embeddings para la base de conocimiento con Anthropic,
   sin impedir por ello los adjuntos normales admitidos por Claude;
7. hacer configurables desde el plugin todos los valores de persistencia, límites,
   cuotas y presupuestos;
8. admitir múltiples conexiones nominadas por proveedor y seleccionar una conexión
   autorizada desde cada asistente;
9. prohibir el fallback automático entre proveedores;
10. utilizar el RAG portable como opción predeterminada y mantener los motores
    nativos de OpenAI/Gemini como alternativas explícitas;
11. limitar las tools iniciales a contenidos del curso, calendario, datos propios de
    progreso/calificaciones/entregas, participantes autorizados y búsqueda web;
12. adoptar la política propuesta de backup y restauración;
13. utilizar avisos de privacidad versionados con aceptación registrable cuando el
    administrador la exija.

Continúan pendientes de prueba o validación:

1. límite seguro de chunks y rendimiento del backend Moodle en MySQL/MariaDB y
   PostgreSQL;
2. calidad de recuperación multilingüe y en español de los modelos de embeddings
   candidatos;
3. valores predeterminados definitivos, que se revisarán con pruebas de uso aunque
   sean configurables;
4. contrato común que permita utilizar los motores nativos de OpenAI/Gemini o el RAG
   portable sin alterar el núcleo de conversación.

El modelo de datos, los contratos y los flujos técnicos derivados de estas decisiones
se especifican a continuación en la sección 34. Deberán validarse mediante los spikes
y contract tests indicados antes de fijar `install.xml` como definitivo.

---

## 34. Especificación técnica inicial

Esta sección convierte las decisiones anteriores en una primera especificación
implementable. Sigue siendo revisable, pero fija una base coherente para `install.xml`,
las clases PHP y las pruebas. Cuando contradiga una hipótesis de las secciones 1-32,
prevalecen las secciones 33 y 34.

### 34.1 Invariantes

1. Moodle es la fuente de verdad de asistentes, configuración, archivos originales,
   conversaciones y permisos.
2. Ningún identificador remoto forma parte de la identidad de una entidad local.
3. Todo acceso parte de un `contextid` y una comprobación de capability.
4. La configuración efectiva se resuelve como `global → assistant → placement` y se
   captura en cada ejecución para que sea auditable.
5. Proveedor de chat, motor de conocimiento, proveedor de embeddings y almacén
   vectorial son decisiones independientes.
6. No existe fallback automático entre proveedores ni entre Moodle y Qdrant.
7. Los originales se guardan mediante Moodle File API; la base de datos solo conserva
   metadata, texto extraído, chunks y vectores.
8. Los procesos lentos o reintentables se ejecutan mediante tareas ad hoc.
9. Las transiciones críticas usan transacciones y Lock API; no se confía en que cron
   se ejecute en un único nodo.
10. Los secretos se cifran con `\core\encryption` y nunca se incluyen en backups,
    exportaciones, logs, eventos o snapshots de configuración.
11. Los estados se representan mediante constantes de texto, no mediante enums de
    base de datos.
12. Los campos JSON tienen esquema y versión; no se aceptan estructuras arbitrarias.

### 34.2 Convenciones de almacenamiento

- Prefijo de tablas: `block_aiassistant_`.
- Todas las tablas tendrán `id` autoincremental y, cuando sean mutables,
  `timecreated` y `timemodified`.
- Los timestamps serán enteros Unix de Moodle.
- Las cantidades monetarias se guardarán en `DECIMAL`, nunca en coma flotante.
- Los vectores se guardarán como binario versionado, no como JSON de números.
- Los IDs públicos expuestos al navegador serán UUID aleatorios o tokens opacos; los
  IDs autoincrementales nunca bastarán como autorización.
- Las claves foráneas se declararán en XMLDB y cada consulta frecuente dispondrá de
  índice específico.
- Las eliminaciones complejas pasarán primero a `deleting`; una tarea completará la
  limpieza remota y local.
- El contenido de archivos seguirá estas File API areas:

```text
assistant_knowledge   itemid = documentid
placement_knowledge   itemid = documentid
message_attachment    itemid = attachmentid
extracted_content     itemid = documentversionid
```

### 34.3 Núcleo, conexiones y configuración

#### `block_aiassistant_conn`

Conexión nominada creada por un administrador.

```text
id
name
providercode        openai | anthropic | gemini | voyage | qdrant
adapterversion
enabled
status              unchecked | ready | degraded | disabled
nonsecretjson       endpoint, project, region y opciones no secretas
lastchecked
lastcheckerror      mensaje saneado
createdby
timecreated
timemodified
```

Los propósitos admitidos (`chat`, `embedding`, `vector`, `websearch`) se derivan del
adaptador y se validan al guardar; no se confía en un valor aportado por el formulario.

#### `block_aiassistant_connsec`

Secretos cifrados de una conexión.

```text
id
connectionid        FK conn
secretname
ciphertext          resultado de \core\encryption::encrypt()
fingerprint         hash no reversible para detectar cambios
timemodified
```

Índice único: `(connectionid, secretname)`. La tabla se excluye siempre de backup y
Privacy API. La pantalla solo podrá reemplazar o borrar un secreto, nunca recuperarlo.

#### `block_aiassistant_connctx`

Allowlist opcional de contextos en los que puede seleccionarse una conexión.

```text
id
connectionid        FK conn
contextid           FK context
timecreated
```

Índice único: `(connectionid, contextid)`. Sin filas, la conexión se considera
disponible en todo el sitio para usuarios con la capability necesaria. Con filas,
será visible en esos contextos y sus descendientes.

#### `block_aiassistant_model`

Snapshot cacheado del catálogo de modelos de una conexión.

```text
id
connectionid        FK conn
modelcode           identificador opaco del proveedor
displayname
enabled
capabilitiesjson
metadatajson        context window, límites y lifecycle conocidos
source              remote | manual
fetchedat
expiresat
```

Índice único: `(connectionid, modelcode)`. Si falla la actualización se conserva el
último snapshot válido y se muestra como desactualizado. Los modelos manuales no
caducan.

#### `block_aiassistant_cfgscope`

Nodo de la cadena de herencia.

```text
id
parentid            FK cfgscope, nulo solo para global
scopekind           global | assistant | placement
revision
timecreated
timemodified
```

Existirá exactamente un scope global. Un scope de asistente tendrá como padre el
global; uno de colocación tendrá como padre el scope de su asistente. `revision`
subirá con cualquier cambio y formará parte de las claves de caché.

#### `block_aiassistant_binding`

Selección heredable de conexiones y modelos.

```text
id
scopeid             FK cfgscope
purpose             chat | embedding | vector | websearch | knowledge
valuemode           inherit | value | disabled
connectionid        FK conn, nullable
modelrecordid       FK model, nullable
enginecode          portable | openai_native | gemini_native, cuando proceda
optionsjson
timemodified
```

Índice único: `(scopeid, purpose)`. El validador exige combinaciones coherentes; por
ejemplo, `value` para embeddings requiere conexión y modelo compatibles.

#### `block_aiassistant_setting`

Ajustes heredables no relacionales.

```text
id
scopeid             FK cfgscope
settingkey          clave registrada en un catálogo del plugin
valuemode           inherit | value | disabled
valuejson           valor validado contra el esquema de settingkey
timemodified
```

Índice único: `(scopeid, settingkey)`. Instrucciones, presentación, parámetros de
generación, tools activas, retención y límites utilizan este mecanismo. No se usa
como almacén genérico para entidades o secretos.

#### `block_aiassistant_asst`

Asistente reutilizable.

```text
id
publicid            UUID único
contextid           contexto propietario
configscopeid       FK cfgscope, único
name
description
status              active | disabled | pending_configuration | deleting
createdby
timecreated
timemodified
```

Índices: `publicid` único, `(contextid, status)` y `createdby`.

#### `block_aiassistant_place`

Colocación concreta asociada a una instancia del bloque.

```text
id
publicid            UUID único
blockinstanceid     FK block_instances, único
assistantid         FK asst
contextid           contexto efectivo de la colocación
configscopeid       FK cfgscope, único
status              active | disabled | deleting
timecreated
timemodified
```

Las conversaciones pertenecen a esta tabla. Cambiar de asistente solo será posible
si la colocación no tiene conversaciones o mediante un flujo explícito que preserve
su historial y registre el cambio.

### 34.4 Conocimiento y archivos

#### `block_aiassistant_kbase`

Base de conocimiento base u overlay.

```text
id
scopeid             FK cfgscope, único
kind                assistant | placement
status              active | disabled | deleting
timecreated
timemodified
```

#### `block_aiassistant_doc`

Documento lógico estable.

```text
id
knowledgebaseid     FK kbase
publicid            UUID único
name
status              pending | processing | ready | stale | failed | deleting
currentversion      número de versión activa, nullable
createdby
timecreated
timemodified
```

El original de cada versión se encuentra en File API. El documento permite sustituir
el archivo sin romper citas históricas.

#### `block_aiassistant_docver`

Versión inmutable del documento.

```text
id
documentid          FK doc
versionno
contenthash         SHA-256 del original
mimetype
filesize
status              pending | extracting | ready | failed | deleting
pagecount
charcount
extractorversion
errorcode
errormessage        saneado
timecreated
timeprocessed
```

Índices únicos: `(documentid, versionno)` y `(documentid, contenthash)`. El texto
extraído completo, si se conserva, se guarda en `extracted_content` para no crear una
fila LONGTEXT adicional de uso infrecuente.

#### `block_aiassistant_chunk`

Fragmentos extraídos y citables.

```text
id
documentversionid   FK docver
chunkno
contenttext         LONGTEXT
contenthash
tokenestimate
locatorjson         página, diapositiva, hoja, encabezados y offsets
timecreated
```

Índice único: `(documentversionid, chunkno)`. La combinación de chunker, tamaño,
overlap y normalización se versionará en el índice, no se inferirá del contenido.

#### `block_aiassistant_kindex`

Generación concreta de un índice de conocimiento.

```text
id
knowledgebaseid     FK kbase
generation
enginecode          portable | openai_native | gemini_native
embeddingconnid     FK conn, nullable
embeddingmodel
vectorbackend       moodle | qdrant | native
vectorconnid        FK conn, nullable
dimension
configjson          chunker, embedding y retrieval versionados
status              building | ready | stale | failed | deleting
isactive
errorcode
errormessage        saneado
timecreated
timeready
```

Solo habrá un índice activo por base de conocimiento, garantizado por servicio y
Lock API. El anterior no se retira hasta que la nueva generación esté `ready`.

La recuperación conjunta de base y overlay no presupone que ambos índices compartan
modelo de embeddings. El motor portable consultará cada índice con su propio modelo
y fusionará rankings mediante una estrategia como Reciprocal Rank Fusion; nunca
comparará directamente distancias producidas por espacios vectoriales distintos.

Los motores nativos declararán `knowledge.multistore`. Si un proveedor no permite
consultar conjuntamente la base del asistente y el overlay de la colocación, el
adaptador creará un índice remoto efectivo para esa colocación. Esto puede duplicar
embeddings remotos, pero no archivos originales ni documentos lógicos en Moodle, y
se mostrará en la estimación de almacenamiento/coste antes de activarlo.

#### `block_aiassistant_idxdoc`

Estado de una versión documental dentro de un índice.

```text
id
indexid             FK kindex
documentversionid   FK docver
status              pending | processing | ready | failed | deleting
attempts
nextruntime
errorcode
errormessage        saneado
timemodified
```

Índice único: `(indexid, documentversionid)`.

#### `block_aiassistant_vector`

Vector asociado a un chunk en el backend Moodle o referencia a un punto externo.

```text
id
indexid             FK kindex
chunkid             FK chunk
vectorformat        f32le-v1, u otro formato versionado
vectorblob          BLOB nullable para Qdrant/native
normvalue           nullable
remoteid            nullable
timecreated
```

Índice único: `(indexid, chunkid)`. Antes de habilitar dimensiones o formatos nuevos
se validarán tamaño de fila, memoria y rendimiento en todas las bases soportadas.

#### `block_aiassistant_remote`

Registro auxiliar de recursos remotos y su limpieza.

```text
id
connectionid        FK conn
localtype           kindex | idxdoc | attachment | run
localid
remotetype          file | store | response | operation
remoteid
status              creating | ready | deleting | failed
metadatajson        sin contenido personal innecesario
attempts
nextruntime
timecreated
timemodified
```

Índice único: `(connectionid, localtype, localid, remotetype)`. Es una relación
polimórfica deliberada para IDs externos auxiliares; el servicio valida la existencia
del objeto local.

### 34.5 Conversaciones, ejecuciones y tools

#### `block_aiassistant_conv`

Conversación de un usuario en una colocación.

```text
id
publicid            UUID único
placementid         FK place
contextid           denormalizado para Privacy API y consultas autorizadas
userid              FK user
title
status              active | archived | deleting
nextsequence        siguiente secuencia de mensaje
expiresat           calculado con la política efectiva
timecreated
timemodified
```

Índices: `(placementid, userid, status, timemodified)`, `(contextid, userid)` y
`expiresat`. La asignación de secuencias se hará dentro de una transacción con lock de
conversación.

#### `block_aiassistant_msg`

Mensaje normalizado e inmutable una vez completado.

```text
id
publicid            UUID único
conversationid      FK conv
sequence
role                user | assistant | system | tool
status              draft | complete | cancelled | failed | deleted
contentjson         lista versionada de content blocks
createdby           FK user, nullable para sistema/proveedor
parentmessageid     FK msg, nullable para reintentos/ramas
timecreated
timemodified
```

Índice único: `(conversationid, sequence)`. Durante streaming solo el mensaje
`draft` puede actualizarse; al completarse no se modifica. Editar/reintentar crea una
nueva rama mediante `parentmessageid`, no reescribe el historial auditado.

Content blocks iniciales:

```text
text
image_ref
file_ref
citation_ref
tool_call_ref
tool_result_ref
notice
```

Cada bloque contiene `type`, `version` y datos validados. No se almacena HTML del
proveedor.

#### `block_aiassistant_attach`

Adjunto de conversación almacenado mediante File API.

```text
id
publicid            UUID único
messageid           FK msg
filename
mimetype
filesize
contenthash
status              pending | ready | failed | deleting
createdby
timecreated
```

El `itemid` de `message_attachment` será este `id`. Los IDs remotos reutilizables se
guardan en `remote`.

#### `block_aiassistant_run`

Ejecución que produce una respuesta.

```text
id
publicid            UUID único
clientrequestid     clave de idempotencia
conversationid      FK conv
assistantid         FK asst
placementid         FK place
requestmessageid    FK msg
responsemessageid   FK msg, nullable hasta crearlo
chatconnectionid    FK conn
modelcode           identificador usado
status              queued | running | waiting_tool | cancel_requested | completed | cancelled | failed
configsnapshot      configuración efectiva saneada y versionada
providerrequestid   identificador auxiliar
finishreason
errorcode           código normalizado
errormessage        saneado
startedat
firsttokenat
completedat
timecreated
```

Índice único: `(conversationid, clientrequestid)`. `configsnapshot` no contiene
secretos ni el texto completo de documentos; sí conserva revisiones, conexiones,
modelos, parámetros, tools y políticas efectivas necesarias para explicar la
ejecución.

#### `block_aiassistant_toolcall`

Invocación de una tool durante un run.

```text
id
runid               FK run
providercallid
toolname
status              proposed | authorised | running | completed | denied | failed
argumentsjson       argumentos validados
resultjson          resultado normalizado y minimizado
authorisedby        FK user, nullable
errorcode
startedat
completedat
```

Índice único: `(runid, providercallid)`. En v1 todas las tools Moodle son de lectura;
`authorised` expresa que capability y política se comprobaron, no una confianza en el
modelo.

#### `block_aiassistant_citation`

Cita vinculada a una respuesta.

```text
id
messageid           FK msg
positionno
sourcekind          knowledge | web
documentversionid   FK docver, nullable
chunkid             FK chunk, nullable
url                 nullable
title
locatorjson
startoffset         nullable
endoffset           nullable
timecreated
```

Índice único: `(messageid, positionno)`. Las URLs se validan y la UI no interpreta
markup recibido del proveedor.

### 34.6 Uso, costes, límites y privacidad

#### `block_aiassistant_rate`

Versión de una tarifa conocida.

```text
id
providercode
modelpattern
operation           chat | embedding | storage | websearch | other
currency
pricejson           unidades y tramos validados
source
versionlabel
validfrom
validto             nullable
timecreated
```

Las tarifas pueden ser administradas y actualizadas sin recalcular el pasado.

#### `block_aiassistant_usage`

Línea de consumo producida por un run o tarea de conocimiento.

```text
id
runid               FK run, nullable
connectionid        FK conn
contextid
assistantid         FK asst, nullable
placementid         FK place, nullable
userid              FK user, nullable
operation
modelcode
inputunits
outputunits
cachedunits
otherunitsjson
rateid              FK rate, nullable
estimatedcost       DECIMAL
currency
latencyms
firsttokenms        nullable
providerusagejson   campos numéricos no normalizados
timecreated
```

Índices por `timecreated` combinados con conexión, contexto, asistente y usuario. No
se guardan prompts ni respuestas en esta tabla.

#### `block_aiassistant_budget`

Presupuesto aplicable a un ámbito.

```text
id
scopekind           site | context | assistant | user
contextid           nullable
assistantid         nullable
userid              nullable
periodkind          day | month | rolling
periodvalue
amount              DECIMAL
currency
warnpercent
behaviour           warn | block
enabled
timecreated
timemodified
```

El servicio valida qué FK corresponde a cada `scopekind`. La reserva previa y el
consumo se calculan bajo Lock API para reducir sobrepasos por concurrencia. Se
documentará que es un control operativo estimado, no una garantía contable.

#### `block_aiassistant_reserve`

Reserva durable de presupuesto mientras una ejecución está abierta.

```text
id
budgetid            FK budget
runid               FK run
amount              DECIMAL
currency
status              active | committed | released | expired
expiresat
timecreated
timemodified
```

Índice único: `(budgetid, runid)`. Un run puede reservar simultáneamente contra los
presupuestos aplicables de sitio, contexto, asistente y usuario. La reconciliación
libera reservas huérfanas y nunca las interpreta como consumo real.

#### `block_aiassistant_usageagg`

Agregados reconstruibles para informes, cuotas y rate limiting duradero.

```text
id
bucketstart
bucketseconds
dimensionkey        hash estable de las dimensiones normalizadas
contextid           nullable
assistantid         nullable
placementid         nullable
userid              nullable
connectionid        nullable
requestcount
inputunits
outputunits
estimatedcost       DECIMAL
currency
timemodified
```

La clave única será `(bucketstart, bucketseconds, dimensionkey)`. El hash evita las
diferencias entre bases de datos al aplicar unicidad sobre varias columnas nullable.
MUC podrá acelerar límites de ventana corta, pero la base de datos seguirá siendo la
fuente durable.

#### `block_aiassistant_consent`

Aceptación versionada de un aviso.

```text
id
consentkey          hash de usuario, contexto, conexión y versión
userid              FK user
contextid           FK context
connectionid        FK conn, nullable para aviso global
noticeversion
noticehash
status              accepted | withdrawn
timecreated
```

Índice único para `consentkey` y de consulta para `(userid, contextid)`. Retirar la aceptación
impide nuevas ejecuciones afectadas, pero no borra automáticamente datos cuya
retención tenga otra base válida; la UI enlazará con borrado/exportación.

#### `block_aiassistant_audit`

Auditoría mínima independiente del logstore configurado.

```text
id
contextid
actorid             FK user, nullable para cron
actioncode
targettype
targetid
requestid
metadatajson        allowlist, nunca contenido ni secretos
timecreated
```

Se emitirán además eventos Moodle. Esta tabla cubrirá accesos a conversaciones
ajenas, cambios de conexión/presupuesto, consentimientos, aprobación de acciones y
limpieza remota.

### 34.7 Relaciones y reglas de borrado

```text
cfgscope(global)
└── cfgscope(assistant) ── asst ── kbase(base)
    └── cfgscope(placement) ── place ── kbase(overlay)
                                  └── conv ── msg ── attach
                                             └── run ── toolcall

kbase ── doc ── docver ── chunk
  └── kindex ── idxdoc
        └── vector
```

Reglas:

- borrar una colocación elimina sus conversaciones y overlay conforme a retención,
  pero no el asistente compartido;
- borrar un asistente requiere retirar sus colocaciones o confirmar cascada;
- el borrado de un documento crea primero trabajos de limpieza para todos los índices;
- los recursos remotos se eliminan de forma idempotente y reintentable;
- una solicitud de privacidad elimina primero contenido personal local y conserva
  solo el mínimo tombstone técnico necesario para completar borrados remotos;
- nunca se utiliza `ON DELETE CASCADE` como sustituto del servicio de dominio para
  operaciones que requieren File API, auditoría o llamadas externas.

### 34.8 Contratos PHP

La implementación utilizará clases `final`, tipos estrictos y DTOs validados
compatibles con PHP 8.1. No utilizará `readonly class`, disponible a partir de PHP
8.2. Las interfaces viven bajo `block_aiassistant\local\contract` y los adaptadores
bajo `block_aiassistant\local\provider`.

#### Descubrimiento y conexión

```php
interface provider_adapter_interface {
    public function get_descriptor(): provider_descriptor;
    public function list_models(connection $connection): array;
    public function get_model_capabilities(
        connection $connection,
        string $modelid
    ): model_capabilities;
    public function health_check(connection $connection): health_result;
}

interface connection_repository_interface {
    public function get_authorised(int $connectionid, \context $context): connection;
    public function get_secret(connection $connection, string $name): string;
}
```

El repositorio devuelve secretos únicamente al adaptador backend. Los DTOs enviados
a Mustache o JavaScript nunca contienen `ciphertext`, API keys ni cabeceras.

#### Chat y streaming

```php
interface chat_provider_interface {
    public function create_response(
        connection $connection,
        chat_request $request
    ): chat_response;

    /** @return \Traversable<response_event> */
    public function stream_response(
        connection $connection,
        chat_request $request,
        cancellation_interface $cancellation
    ): \Traversable;
}

interface cancellation_interface {
    public function is_cancelled(): bool;
    public function throw_if_cancelled(): void;
}
```

`chat_request` incluye modelo, instrucciones, mensajes normalizados, adjuntos,
fragmentos RAG, definiciones de tools, parámetros y metadata mínima. No recibe
entidades `$DB` mutables.

`response_event` es una unión validada de:

```text
response.started
content.started
text.delta
citation.added
tool_call.started
tool_call.arguments.delta
tool_call.ready
usage.updated
content.completed
response.completed
response.cancelled
response.failed
```

Todos los eventos contienen `runid`, `sequence`, `timecreated` y payload tipado. El
adaptador puede ignorar eventos remotos desconocidos, pero nunca inventar una
capability que el modelo no declare.

#### Embeddings y almacenes vectoriales

```php
interface embedding_provider_interface {
    public function embed_documents(
        connection $connection,
        embedding_request $request
    ): embedding_batch;

    public function embed_query(
        connection $connection,
        embedding_query $query
    ): embedding_vector;
}

interface vector_store_interface {
    public function create_index(index_definition $definition): index_handle;
    public function upsert(index_handle $index, array $vectors): void;
    public function delete(index_handle $index, array $chunkids): void;
    public function search(
        index_handle $index,
        embedding_vector $query,
        retrieval_options $options
    ): retrieval_result;
    public function drop_index(index_handle $index): void;
    public function health_check(): health_result;
}
```

Implementaciones iniciales:

```text
moodle_vector_store
qdrant_vector_store
openai_embedding_provider
gemini_embedding_provider
voyage_embedding_provider
```

Qdrant recibe siempre filtros de tenant derivados en backend; el llamante no puede
proporcionar directamente `assistantid`, `knowledgebaseid` o filtros arbitrarios.

#### Motores de conocimiento

```php
interface knowledge_engine_interface {
    public function ensure_index(knowledge_configuration $configuration): index_state;
    public function queue_document(int $documentversionid): void;
    public function remove_document(int $documentid): void;
    public function retrieve(knowledge_query $query): retrieval_result;
    public function get_status(int $knowledgebaseid): knowledge_status;
}
```

Implementaciones:

```text
portable_knowledge_engine
openai_native_knowledge_engine
gemini_native_knowledge_engine
```

Todos devuelven `retrieval_result` con fragmentos y citas normalizadas. El
orquestador no conoce vector store IDs, file IDs ni estructuras de citas específicas.

#### Extracción documental

```php
interface document_extractor_interface {
    public function supports(string $mimetype): bool;
    public function extract(stored_document $document): extracted_document;
}

interface chunker_interface {
    /** @return iterable<document_chunk> */
    public function chunk(extracted_document $document, chunking_options $options): iterable;
    public function get_version(): string;
}
```

Cada extractor conserva localizadores de origen. Un formato no se anuncia como
compatible hasta que el extractor, backup, límites y pruebas de seguridad estén
disponibles.

#### Tools Moodle y búsqueda web

```php
interface tool_interface {
    public function get_definition(): tool_definition;
    public function authorise(tool_context $context, array $arguments): void;
    public function execute(tool_context $context, array $arguments): tool_result;
}

interface tool_registry_interface {
    /** @return array<tool_interface> */
    public function get_enabled(effective_configuration $configuration): array;
}
```

`tool_definition` indicará `executionmode = local | provider`. Las tools Moodle son
locales y pasan por `authorise()`/`execute()`. La búsqueda web gestionada por OpenAI,
Anthropic o Gemini se traduce como tool del proveedor; sus eventos, consumo, consultas
y citas vuelven al contrato normalizado y quedan sujetos a la misma allowlist.

Tools iniciales previstas:

```text
course_information
course_contents
calendar_dates
my_progress
my_grades
my_submissions
course_participants
web_search
```

Las tools `my_*` obtienen el usuario de `tool_context`; sus esquemas no aceptan
`userid`. `course_participants` vuelve a comprobar permisos y alcance en cada llamada.
`web_search` se implementa mediante adapters/capabilities del proveedor y devuelve
resultados citables normalizados.

#### Configuración, cuotas y orquestación

```php
interface configuration_resolver_interface {
    public function resolve(int $placementid): effective_configuration;
}

interface quota_manager_interface {
    public function reserve(execution_estimate $estimate): quota_reservation;
    public function commit(quota_reservation $reservation, usage_record $actual): void;
    public function release(quota_reservation $reservation): void;
}

interface conversation_orchestrator_interface {
    /** @return \Traversable<response_event> */
    public function stream(conversation_command $command): \Traversable;
    public function cancel(int $runid, int $userid): void;
}
```

`effective_configuration` es inmutable durante un run e incluye revisiones de los
scopes resueltos. La caché usa `(globalscope.revision, assistantscope.revision,
placementscope.revision)`.

#### Errores normalizados

```text
configuration_exception
authorisation_exception
consent_required_exception
capability_unavailable_exception
quota_exceeded_exception
rate_limited_exception
provider_authentication_exception
provider_request_exception
provider_transient_exception
provider_content_blocked_exception
knowledge_not_ready_exception
tool_validation_exception
tool_execution_exception
```

Cada error tiene código estable, mensaje traducible seguro, carácter reintentable y
metadata saneada. El cuerpo remoto completo solo puede aparecer temporalmente en un
log de diagnóstico expresamente habilitado y nunca si contiene contenido o secretos.

### 34.9 Flujo de creación y configuración

#### Crear asistente

```text
require capability en contexto propietario
→ iniciar transacción
→ crear cfgscope hijo del global
→ crear assistant
→ crear kbase base
→ validar bindings/settings
→ registrar evento y auditoría
→ commit
```

#### Añadir bloque

```text
Moodle crea block_instance
→ require addinstance y acceso al contexto
→ seleccionar asistente visible o crear uno
→ crear cfgscope de placement hijo del assistant
→ crear placement y kbase overlay
→ guardar únicamente blockinstanceid/config mínima en configdata
```

La configuración funcional no se duplicará dentro de `block_instances.configdata`.

#### Cambiar configuración

```text
validar capability y sesskey
→ validar esquema y compatibilidad de capabilities
→ transacción: escribir binding/setting + incrementar scope.revision
→ invalidar MUC
→ si afecta RAG: crear nueva generación y encolar reindexación
→ auditar diferencias sin secretos
```

### 34.10 Flujo de conversación con streaming

```text
1. require_login + context + block visibility + use capability
2. resolver placement y configuración efectiva
3. verificar aviso/consentimiento aplicable
4. validar adjuntos, antivirus, cuota, concurrencia y clientrequestid
5. transacción: crear mensaje user + run + mensaje assistant draft
6. cerrar escritura de sesión Moodle para no bloquear otras peticiones del usuario
7. reservar presupuesto/cuota máxima estimada
8. recuperar base assistant + overlay placement, si están activas
9. construir request normalizado con contexto mínimo y tools permitidas
10. abrir streaming del proveedor seleccionado
11. traducir eventos; persistir el borrador de forma acotada, no por token
12. ante tool_call: validar esquema, capability y permisos; ejecutar; continuar bucle
13. completar mensaje, citas, uso, costes y run en una transacción
14. confirmar reserva con consumo real y emitir evento Moodle
```

El endpoint entregará SSE o un stream equivalente mediante `fetch`. Los deltas se
envían directamente al cliente y se agrupan antes de actualizar `msg.contentjson`
para evitar una escritura por token. Una reconexión obtiene el último borrador
persistido y el estado del run; no depende de conservar cada delta en base de datos.

Cancelación:

```text
cliente envía cancel(run publicid, sesskey)
→ comprobar propiedad/capability
→ marcar cancel_requested mediante servicio de cancelación
→ adapter cancela o cierra la conexión si la API lo permite
→ conservar respuesta parcial como cancelled
→ contabilizar el uso conocido
```

Perder la conexión del navegador no implica por sí solo borrar la conversación. El
orquestador intentará cancelar para evitar coste innecesario y dejará un estado
recuperable.

No habrá fallback a otro proveedor. Los errores transitorios podrán reintentarse solo
contra la misma conexión/proveedor y antes de haber emitido contenido irreversible;
en otro caso el run finalizará como `failed` con opción manual de reintento.

### 34.11 Flujo documental e indexación

#### Nueva versión

```text
validar capability, formato, tamaño, cuota y antivirus
→ guardar original en File API
→ calcular SHA-256
→ crear doc/docver pending
→ encolar extract_document_task(documentversionid)
```

#### Extracción

```text
adquirir lock docver
→ pending → extracting
→ extraer texto y localizadores
→ generar chunks versionados
→ transacción: reemplazar chunks incompletos y marcar docver ready
→ encolar index_document_task por cada índice building/active afectado
```

#### RAG portable

```text
adquirir lock index + docver
→ idxdoc processing
→ generar embeddings por lotes
→ upsert en Moodle o Qdrant
→ verificar conteo/dimensión
→ idxdoc ready
→ activar generación cuando todos los documentos requeridos estén ready
```

#### RAG nativo

```text
crear/reutilizar store remoto
→ subir versión original desde File API
→ esperar/pollear operación remota mediante tareas, nunca desde la petición web
→ registrar remote IDs
→ normalizar estado y citas
```

#### Cambio de motor, embeddings o vector backend

```text
crear kindex generation N+1 building
→ reindexar siempre desde originales/chunks Moodle
→ validar búsquedas de humo y estado ready
→ transacción: activar N+1 y marcar N stale
→ encolar limpieza de N tras periodo de gracia
```

Si Qdrant no responde se conserva el índice y se informa `knowledge_not_ready`; no se
escribe ni busca silenciosamente en Moodle.

### 34.12 Tareas programadas y ad hoc

Ad hoc:

```text
extract_document_task
index_document_task
build_index_task
delete_remote_object_task
reindex_knowledgebase_task
generate_conversation_title_task
```

Programadas:

```text
refresh_model_catalogs_task
purge_expired_conversations_task
purge_operational_data_task
retry_remote_deletions_task
rollup_usage_task
reconcile_budgets_task
health_check_connections_task
cleanup_stale_indices_task
```

Las tareas reciben IDs locales mínimos, vuelven a cargar y autorizar el estado actual,
son idempotentes y usan los reintentos de Task API solo para fallos transitorios. No
se introducen API keys, prompts o textos documentales en `customdata`.

### 34.13 Backup, restore y duplicación

Incluidos:

```text
assistant + scopes + settings + bindings saneados
placement
kbase + doc + docver + archivos originales
metadata necesaria para regenerar chunks e índices
```

Excluidos:

```text
connsec y cualquier secreto
conversaciones, mensajes, adjuntos de conversación y consentimientos
runs, tool calls, uso, costes, presupuestos de usuario y auditoría
model cache
vectores e IDs remotos
```

Los bindings se exportan mediante referencias simbólicas a proveedor y propósito, no
mediante IDs de conexión. Restore ofrece remapeo; si no existe una conexión compatible,
el asistente queda `pending_configuration`. Los chunks pueden omitirse y regenerarse
para reducir el backup; los originales son obligatorios si se incluye conocimiento.

### 34.14 Privacy API

El provider declarará tablas, File API areas y destinos externos. Implementará
metadata, contextos por usuario, exportación, borrado por usuario, listado de usuarios
en contexto y borrado de todos los usuarios en contexto.

Exportación por colocación:

```text
conversaciones y mensajes propios
adjuntos propios
citas y tool results visibles dentro de esas conversaciones
consentimientos
uso atribuible al usuario sin secretos ni datos de otros usuarios
```

Borrado:

- elimina o anonimiza conversaciones según la solicitud y obligación aplicable;
- retira adjuntos mediante File API;
- elimina consentimientos;
- conserva agregados únicamente si ya no permiten identificar al usuario;
- encola eliminación remota con tombstone mínimo y auditable;
- nunca borra documentos docentes compartidos solo porque un usuario los haya subido
  sin comprobar antes propiedad, contexto y política institucional.

### 34.15 Pruebas que bloquean la implementación definitiva

1. Benchmark del backend Moodle con 256, 768, 1024 y 1536 dimensiones y distintos
   números de chunks en MySQL/MariaDB y PostgreSQL.
2. Prueba de extracción y citas para cada formato inicial.
3. Contract tests grabados y tests live opcionales para chat, streaming, cancelación,
   visión, embeddings, web search y uso en OpenAI, Anthropic y Gemini.
4. Pruebas de aislamiento de contexto, conexiones permitidas y Qdrant tenant filters.
5. Carreras: doble envío, doble cron, reindexación simultánea, cancelación y borrado.
6. Backup/restore dentro del sitio y hacia otro sitio sin credenciales.
7. Privacy API y borrado remoto fallido/reintentado.
8. Accesibilidad, múltiples bloques por página y recuperación tras corte de streaming.

Tras estos spikes se fijarán límites definitivos, formatos iniciales y valores de
caché. Ninguno requiere cambiar el modelo conceptual anterior.

---

## 35. Estado inicial de implementación

Primer incremento creado el 20 de agosto de 2026:

```text
version.php                    metadata, Moodle mínimo 4.5, alpha 0.1.0
block_aiassistant.php          bloque instalable y múltiples colocaciones
settings.php                   persistencia, archivos, cuotas y límites globales
db/access.php                  capabilities iniciales sin tools de escritura
db/install.xml                 30 tablas del modelo de la sección 34
db/install.php                 creación del configscope global
lang/en/block_aiassistant.php  idioma base inglés
lang/es/block_aiassistant.php  traducción inicial española
README.md                      alcance y estado del prototipo
```

Segundo incremento creado el 20 de agosto de 2026:

```text
connections.php               listado y borrado protegido de conexiones
connection.php                alta y edición administrativa
classes/form/connection_form.php
                              formulario y validación por tipo de proveedor
classes/local/connection/provider_registry.php
                              catálogo inicial de tipos y requisitos
classes/local/connection/repository.php
                              persistencia, autorización y secretos cifrados
templates/connections.mustache listado Bootstrap reemplazable por el tema
tests/local/connection/repository_test.php
                              ciclo de vida, cifrado y catálogo de proveedores
```

El CRUD admite conexiones nominadas OpenAI, Anthropic, Gemini, Voyage AI y Qdrant.
El tipo de una conexión es inmutable tras crearla; editar una conexión invalida su
estado remoto y la deja en `unchecked`. Las claves se cifran con
`\core\encryption`, nunca vuelven al formulario y solo se pueden conservar,
reemplazar o eliminar explícitamente. Todavía no se realizan comprobaciones remotas.
El endpoint solo se muestra y almacena para Qdrant, donde es obligatorio. OpenAI,
Anthropic, Gemini y Voyage AI utilizarán sus endpoints oficiales en la v1; gateways,
Azure OpenAI y Vertex AI requerirán tipos o adaptadores explícitos. Organización y
proyecto solo se muestran y almacenan para OpenAI. Región no forma parte de la v1;
se añadirá junto con el soporte explícito de Vertex AI si llega a implementarse.
El formulario oculta también el grupo completo cuando el proveedor no tiene ajustes
no secretos. En edición, el proveedor se presenta como valor fijo más un campo oculto
para que las dependencias de Moodle se inicialicen correctamente sin permitir cambiar
el tipo de una conexión existente.

Tercer incremento creado el 20 de agosto de 2026:

```text
assistants.php                listado y borrado por contexto propietario
assistant.php                 alta y edición de asistentes reutilizables
classes/form/assistant_form.php
                              metadatos, contexto fijo y estado habilitado
classes/local/assistant/repository.php
                              scopes, conocimiento, herencia y auditoría
templates/assistants.mustache listado Bootstrap reemplazable por el tema
tests/local/assistant/repository_test.php
                              ciclo de vida y visibilidad por ancestros
```

Cada alta crea transaccionalmente un UUID, un `cfgscope` hijo del global y una base
de conocimiento propia. Hasta que exista un binding de chat válido queda en
`pending_configuration`. Un asistente puede pertenecer al sistema, una categoría o
un curso; desde un curso son visibles los asistentes habilitados propios y los de
sus contextos ancestros, nunca los de cursos hermanos. Crear, editar y borrar genera
auditoría mínima sin descripción ni otro contenido. El borrado se bloquea mientras
existan colocaciones o documentos de conocimiento.

La administración del plugin se agrupa bajo una única subcategoría «Asistente de
IA» dentro de «Bloques», con entradas para configuración general, conexiones y
asistentes. Las tres páginas visibles comparten pestañas sensibles a capabilities.
La configuración general utiliza una página externa y una plantilla Mustache propia,
pero renderiza los objetos `admin_setting` registrados por Moodle y guarda mediante
`admin_write_settings`; el registro estándar permanece oculto como fuente única de
validación, valores predeterminados y persistencia.

Cuarto incremento creado el 20 de agosto de 2026:

```text
edit_form.php                 selección o creación inline del asistente del bloque
classes/local/placement/repository.php
                              ciclo transaccional de colocación, scope y overlay
templates/block.mustache      estado inicial del bloque reemplazable por el tema
tests/block_aiassistant_test.php
                              integración del bloque y configdata mínimo
tests/local/placement/repository_test.php
                              creación, cambio, aislamiento y eliminación
```

Cada instancia configurada crea una colocación con UUID, un `cfgscope` hijo del
asistente y una base de conocimiento overlay. Puede seleccionar un asistente activo
visible por herencia de contextos o crear uno en el contexto propietario compatible
más cercano. `block_instances.configdata` conserva únicamente `placementid`; el
asistente y toda configuración funcional permanecen normalizados en las tablas del
plugin. Se añadió la capability específica `block/aiassistant:placeassistant`,
separada de cambiar proveedor/modelo. Cambiar de asistente queda bloqueado si ya hay
conversaciones. El borrado actual limpia colocaciones vacías y conserva siempre el
asistente; el borrado completo de conversaciones, archivos y recursos remotos se
incorporará con esos subsistemas antes de habilitarlos.

Quinto incremento creado el 20 de agosto de 2026:

```text
assistant_config.php          proveedor y modelo de chat del asistente
classes/form/chat_binding_form.php
                              modo explícito y campos dependientes
classes/local/configuration/repository.php
                              binding, modelo manual, revisión, estado y auditoría
classes/local/connection/repository.php
                              conexiones disponibles por contexto
tests/local/configuration/repository_test.php
                              contrato común OpenAI, Anthropic y Gemini
```

La configuración de chat acepta `inherit`, `value` y `disabled`. Un valor propio
requiere una conexión activa OpenAI, Anthropic o Gemini visible desde el contexto
propietario y un identificador exacto de modelo. El identificador se normaliza como
modelo `source=manual`; el futuro catálogo remoto podrá reutilizar el mismo registro
y binding. Guardar incrementa la revisión del scope y activa el asistente cuando el
binding local es utilizable. Heredar o desactivar lo devuelve a
`pending_configuration` mientras no exista resolución global efectiva.

Corrección de estructura en `0.5.1-alpha`: la herencia no se representa como una
opción general del formulario. El binding proveedor/modelo y cada setting
(`instructions`, `maxoutputtokens`, `conversationstarters`) conservan
su propio selector `inherit | value | disabled`, su validación y su fila normalizada.
La operación conjunta incrementa una sola vez la revisión del scope y audita solo
las claves modificadas, nunca el contenido de instrucciones o starters.

Sexto incremento creado el 20 de agosto de 2026:

```text
placement_config.php          sobrescrituras funcionales por bloque
classes/local/configuration/resolver.php
                              snapshot efectivo de las tres capas
block_aiassistant.php         acceso a personalización y estado efectivo
```

Una colocación puede heredar, sobrescribir o desactivar independientemente los
mismos parámetros del asistente. La página se enlaza desde el pie del bloque solo
para usuarios con permiso de selección de proveedor. El resolver recorre global,
asistente y colocación, aplica cada `valuemode`, comprueba conexión/modelo activos,
impone el techo global de tokens y devuelve las tres revisiones que identificarán el
snapshot inmutable de una futura ejecución.

Validaciones ejecutadas:

- XML bien formado;
- validación contra `xmldb.xsd` de Moodle 4.5;
- validación contra `xmldb.xsd` de Moodle 5.2;
- nombres de índices derivados de sus campos según convención XMLDB;
- referencias locales y nombres de tablas/campos comprobados;
- sintaxis PHP válida para todos los archivos creados;
- correspondencia de strings utilizados en settings para inglés y español;
- instalación real mediante el CLI de actualización de Moodle 5.2.2
  (`2026042002`, build 20260810);
- registro de la versión `2026082000`, creación de las 30 tablas y del único
  `configscope` global inicial;
- carga e instanciación real de `block_aiassistant`, con múltiples instancias y
  disponibilidad en todos los formatos;
- respuesta HTTP 200 de la instalación local en `https://learn.studiolxd.test/`;
- actualización real a `0.2.0-alpha` (`2026082001`) en Moodle 5.2.2;
- prueba transaccional de alta, edición y borrado con credencial ficticia, verificando
  cifrado, huella, descifrado exclusivo del backend y limpieza final;
- registro de la página externa bajo la capability
  `block/aiassistant:managecredentials`;
- compilación y renderizado de `connections.mustache` con estructura Bootstrap;
- PHPUnit 11.5 sobre PHP 8.4: 5 pruebas y 17 aserciones correctas;
- actualización real a `0.3.0-alpha` (`2026082003`) en Moodle 5.2.2;
- prueba transaccional real del asistente, scope, base de conocimiento, actualización,
  auditoría, borrado y limpieza completa;
- registro y renderizado Bootstrap/Mustache de la administración de asistentes;
- suites de conexiones y asistentes: 8 pruebas y 34 aserciones correctas;
- actualización real a `0.3.1-alpha` (`2026082004`) en Moodle 5.2.2;
- árbol administrativo verificado con una categoría y exactamente tres páginas hijas;
- navegación por pestañas renderizada con enlaces condicionados por capabilities;
- actualización real a `0.3.2-alpha` (`2026082005`) en Moodle 5.2.2;
- página general verificada con formulario `adminsettings`, settings reales, `sesskey`,
  acción explícita de guardado y plantilla reemplazable;
- pipeline `admin_write_settings` ejecutado sin errores conservando el valor probado.
- actualización real a `0.4.0-alpha` (`2026082006`) en Moodle 5.2.2;
- creación y cambio transaccional de colocaciones con scope heredado y conocimiento
  overlay, manteniendo el asistente reutilizable al retirar la colocación;
- integración del ciclo de configuración del bloque con creación inline y
  `configdata` reducido exclusivamente a `placementid`;
- PHPUnit 11.5 sobre PHP 8.4: 12 pruebas y 52 aserciones correctas.
- hotfix `0.4.1-alpha` (`2026082007`): opciones de selección apiladas,
  validación condicional del alta inline, render Mustache mediante el renderer core y
  listado global de todos los asistentes con su contexto propietario;
- suites completas tras el hotfix: 12 pruebas y 59 aserciones correctas.
- actualización real a `0.5.0-alpha` (`2026082008`) en Moodle 5.2.2;
- binding de chat explícito, modelos manuales normalizados y conexiones filtradas por
  proveedor y contexto;
- suites completas: 14 pruebas y 79 aserciones correctas.
- actualización real a `0.5.1-alpha` (`2026082009`) en Moodle 5.2.2;
- herencia independiente por parámetro para chat, instrucciones,
  tokens de salida e inicios de conversación;
- suites completas: 15 pruebas y 86 aserciones correctas.
- actualización real a `0.6.0-alpha` (`2026082010`) en Moodle 5.2.2;
- sobrescrituras por colocación y resolver efectivo global → asistente → colocación;
- suites completas: 16 pruebas y 93 aserciones correctas.
- actualización real a `0.6.1-alpha` (`2026082011`) en Moodle 5.2.2;
- retirada del parámetro de temperatura, cuyos registros anteriores se eliminan en
  la actualización;
- valores globales configurables para instrucciones e inicios de conversación, con
  los tokens máximos como valor efectivo inicial;
- selector simplificado a «Valor predeterminado» y presentación del valor efectivo
  bajo cada campo del asistente o de la colocación.
- suites completas: 19 pruebas y 100 aserciones correctas, incluida la comprobación
  del HTML renderizado por el formulario.
- ajuste posterior `0.6.2-alpha` (`2026082012`): conexión y modelo globales
  configurables completan el origen real de los valores predeterminados.

Séptimo incremento creado el 20 de agosto de 2026:

```text
classes/local/contract/provider_adapter_interface.php
classes/local/provider/*_adapter.php
                              descubrimiento OpenAI, Anthropic y Gemini
classes/local/connection/checker.php
                              comprobación segura y sincronización del catálogo
models.php                    catálogo cacheado legible por conexión
```

La comprobación utiliza exclusivamente endpoints de listado de modelos y no genera
contenido. Las respuestas se normalizan en DTOs comunes; los secretos
solo alcanzan el adaptador backend y nunca se guardan en errores, auditoría o HTML.
Un resultado correcto actualiza modelos remotos con caducidad de 24 horas. Un fallo
marca la conexión como degradada, conserva el último snapshot válido y almacena solo
una categoría saneada. Gemini autentica mediante `x-goog-api-key` para evitar claves
en URLs.

El ajuste `0.7.1-alpha` (`2026082014`) integra el catálogo cacheado en la
configuración del asistente y de cada colocación. Cada conexión ofrece sus modelos
disponibles en un selector y mantiene «Modelo manual» como escape explícito para
identificadores nuevos o no anunciados. OpenAI se filtra a familias conversacionales
GPT/ChatGPT y de razonamiento `o…`, excluyendo audio, tiempo real, transcripción,
imagen, embeddings y moderación; Anthropic ya publica modelos conversacionales y
Gemini se filtra por `generateContent`.

Ya no existe una acción «Comprobar» independiente. Al guardar una conexión de chat
activa se validan las credenciales y se refresca el catálogo automáticamente; al
desactivarla no se realiza ninguna llamada remota. Un fallo de comprobación no
revierte el guardado ni elimina el último catálogo válido.

La versión `0.7.0-alpha` (`2026082013`) se instaló correctamente en Moodle 5.2.2.
PHPUnit 11.5 sobre PHP 8.4 completó 25 pruebas y 124 aserciones, incluyendo
cabeceras por proveedor, normalización de catálogos, saneado de errores, refresco
transaccional y conservación del último snapshot tras un fallo.

El ajuste `0.7.1-alpha` se instaló correctamente en Moodle 5.2.2. Tras reconstruir
el entorno PHPUnit, la suite completa contiene 27 pruebas y 135 aserciones,
incluyendo selector de catálogo, filtrado de modelos OpenAI y conservación del estado
de conexiones desactivadas sin llamadas remotas.

El ajuste `0.7.3-alpha` (`2026082016`) lleva el mismo selector dependiente a la
configuración general: el catálogo cambia al seleccionar otra conexión y conserva
el modo manual como escape. El control usa una clase `admin_setting`, una plantilla
Mustache y comportamiento AMD propios, sin CSS específico. La inicialización queda
declarada en la propia plantilla para garantizar que el cambio catálogo/manual se
active al renderizar el componente. La suite completa contiene 28 pruebas y 141
aserciones correctas.

El ajuste `0.7.4-alpha` (`2026082017`) separa el estado de ciclo de vida persistido
del estado de configuración mostrado. El listado calcula la configuración efectiva:
un asistente que hereda una conexión y un modelo globales utilizables aparece como
«Configurado por defecto», uno con binding propio como «Configurado» y solo queda
«Configuración pendiente» cuando ninguna de las dos vías aporta chat. Este cálculo
es dinámico, por lo que cambiar los valores globales no exige actualizar todas las
filas de asistentes. La suite contiene 29 pruebas y 144 aserciones correctas.

La comprobación de salud general de esa instalación también detectó avisos ajenos a
`block_aiassistant`: deprecaciones de PHP 8.5 en Moodle y otros plugins, varias clases
de tareas de plugins locales no disponibles, cron atrasado y tareas ad hoc antiguas.
No se detectó ningún error referido a este plugin.

Todavía no implementado:

- Privacy API operativa;
- backup/restore;
- extracción, embeddings y vector stores;
- interfaz de chat, transporte autenticado, cancelación y tools;
- tareas programadas y ad hoc;
- pruebas PHPUnit adicionales y Behat;
- prueba equivalente de instalación en Moodle 4.5, 5.0 y 5.1.

---

## 36. Punto de reanudación y seguimiento operativo

Esta sección es el registro corto y autoritativo para retomar el desarrollo. Debe
actualizarse al cerrar cada incremento; las secciones anteriores conservan el diseño
y el razonamiento detallados.

### 36.1 Estado verificado actual

```text
Fecha                   24 de agosto de 2026
Versión                 0.22.0-alpha (2026082118, sin cambio de esquema)
Moodle probado          5.2.2 (build 20260810)
PHP de PHPUnit          8.4.22
Suite                   121 pruebas, 551 aserciones, 0 fallos
Instalación local       /Users/suvi/Dev/studiolxd/learn/moodle
Plugin fuente           /Users/suvi/Dev/studiolxd/moodle-block_ai_assistant
URL administrativa      https://learn.studiolxd.test/blocks/aiassistant/general.php
Repositorio             https://github.com/studiolxd/moodle-block_aiassistant (público, con push)
CI en GitHub Actions    sin verificar en verde (sin créditos en la cuenta del usuario)
CI local (moodle-plugin-ci real, ver 36.9):
  phplint                OK
  validate                OK
  savepoints              OK
  mustache                OK
  phpdoc                  OK (0 errores)
  phpcs                   0 errores / 0 avisos (bajado desde 1104/554; ver 36.9)
  behat                   8/8 escenarios, 70/70 pasos, con Selenium/Chrome real
```

Nota: esta cabecera y el registro de "terminado"/"pendiente" de 36.2-36.4 se
actualizaron por última vez en `0.12.2-alpha`; entre esa versión y `0.21.0-alpha`
el desarrollo continuó sin mantener esta sección al día. Se ha puesto al día ahora
(21 de agosto de 2026) marcando lo realmente terminado (multiproveedor con
tool-calling, RAG portable, base de conocimiento global, Privacy API, límites de
tasa/cuota/concurrencia, reintento con backoff, avatar y mensaje de bienvenida,
modo de herencia "extender", y ahora backup/restore/duplicación) sin reconstruir
el detalle narrativo perdido de cada incremento intermedio.

La suite completa de `2026082019` termina con 41 pruebas, 210 aserciones y 0 fallos.
Mantiene un único aviso ajeno al plugin: el tema local `theme_studiolxd` no define
`pluginname` en su paquete de idioma inglés durante la creación de usuarios de test.
La actualización `2026082019` se aplicó correctamente en la instalación local el
21 de agosto de 2026 y se purgaron las cachés. Los avisos deprecados del CLI proceden
de Moodle y de otros plugins ejecutados con PHP 8.5, no de `block_aiassistant`.

### 36.2 Terminado

- [x] Esqueleto de bloque instalable para Moodle 4.5–5.2 y esquema XMLDB inicial.
- [x] Capabilities iniciales y navegación administrativa agrupada con pestañas.
- [x] Configuración global de persistencia, archivos, límites y valores heredables.
- [x] CRUD de conexiones OpenAI, Anthropic, Gemini, Voyage AI y Qdrant con secretos
  cifrados y campos específicos por proveedor.
- [x] Asistentes reutilizables propietarios de sistema, categoría o curso.
- [x] Colocaciones de bloque que reutilizan o crean asistentes y conservan un scope
  de configuración propio.
- [x] Herencia global → asistente → colocación independiente para chat,
  instrucciones, tokens máximos de salida e inicios de conversación.
- [x] Modos explícitos por parámetro: valor predeterminado, valor propio y
  desactivación explícita.
- [x] Descubrimiento y comprobación de OpenAI, Anthropic y Gemini al guardar una
  conexión activa; conservación del último catálogo válido tras un fallo.
- [x] Filtrado de OpenAI a familias aptas para chat, con modelo manual como escape.
- [x] Selectores de catálogo dependientes de la conexión en configuración global,
  asistente y colocación.
- [x] Estado derivado del asistente: Configurado, Configurado por defecto,
  Configuración pendiente o Desactivado.
- [x] Plantillas Mustache y estructura Bootstrap sin CSS obligatorio del plugin.
- [x] Instalación y actualización real verificadas en Moodle 5.2.2.

### 36.3 Siguiente incremento — generación de chat normalizada

**Estado: terminado en `0.8.0-alpha` (`2026082018`).**

Objetivo: poder enviar una petición de chat equivalente a OpenAI, Anthropic y Gemini
desde una única interfaz PHP, todavía sin construir la interfaz conversacional final.

Orden de implementación:

1. [x] Crear DTOs normalizados compatibles con PHP 8.1 para mensajes, petición,
   respuesta, uso, errores y eventos de streaming descritos en 34.8.
2. [x] Crear `chat_provider_interface` y `cancellation_interface`, separadas del
   adaptador de descubrimiento ya existente.
3. [x] Implementar serialización de peticiones y normalización de respuestas de
   OpenAI, Anthropic y Gemini sin favorecer a un proveedor.
4. [x] Implementar streaming SSE real como secuencia común de eventos, incluyendo al menos
   `response.started`, `text.delta`, `usage.updated`, `response.completed`,
   `response.cancelled` y `response.failed`.
5. [x] Añadir errores saneados comunes, timeouts, cancelación y extracción de uso;
   ninguna respuesta o excepción podrá contener credenciales.
6. [x] Añadir fixture/contract tests sin red para los tres proveedores. Los tests live
   opcionales permanecen en la matriz previa a estabilizar la v1 y nunca usarán
   credenciales salvo activación explícita.

Criterio de cierre: la misma conversación normalizada debe producir una respuesta
normalizada y una secuencia de eventos válida en los tres adaptadores, con tests de
equivalencia y sin escribir todavía conversaciones en Moodle.

Punto exacto dentro del incremento (20 de agosto de 2026):

```text
classes/local/chat/*                         DTOs comunes y cancelación nula
classes/local/contract/chat_provider_interface.php
classes/local/contract/cancellation_interface.php
classes/local/provider/base_chat_adapter.php HTTP JSON y parser SSE seguros
classes/local/provider/openai_chat_adapter.php
classes/local/provider/anthropic_chat_adapter.php
classes/local/provider/gemini_chat_adapter.php
classes/local/provider/chat_provider_manager.php
tests/local/provider/chat_adapters_test.php   fixtures sin red de los tres proveedores
```

La generación no streaming usa OpenAI Responses con `store=false`, Anthropic
Messages y Gemini `generateContent`. Normaliza texto, ID remoto, modelo, motivo de
finalización, tokens de entrada/salida, caché y razonamiento. El streaming procesa
SSE incremental de OpenAI y Anthropic y `streamGenerateContent?alt=sse` de Gemini;
normaliza deltas, uso, finalización, cancelación, fin inesperado y errores sin
propagar cuerpos remotos. Estado de pruebas al cerrar: 37 pruebas, 178 aserciones,
0 fallos.

### 36.3.1 Siguiente incremento — persistencia de conversaciones y runs

**Estado: terminado en `0.9.0-alpha` (`2026082019`).**

Crear el servicio de dominio que escribirá conversaciones, mensajes y runs en las
tablas existentes, con secuencias transaccionales, idempotencia por
`clientrequestid`, mensajes asistentes en estado `draft` durante streaming y cierre
inmutable en `complete | cancelled | failed`. Todavía no se expondrá un endpoint ni
se construirá la UI hasta probar aislamiento, permisos y recuperación de fallos.

Resultado implementado:

- [x] repositorio autorizado de conversaciones, listado propio o supervisado y
  archivo por el propietario;
- [x] contenido normalizado y versionado mediante bloques JSON de texto;
- [x] asignación de dos secuencias por run protegida por lock portable de Moodle y
  transacción, sin SQL específico del motor;
- [x] idempotencia por `(conversationid, clientrequestid)` antes y después del lock;
- [x] mensaje de usuario completo y borrador de asistente creados atómicamente;
- [x] aplicación de eventos normalizados, concatenación de deltas únicamente sobre
  borradores y estados terminales inmutables;
- [x] persistencia acumulativa de tokens y metadatos de uso saneados, preparada para
  añadir tarifas y costes en el incremento de límites;
- [x] retención recalculada desde la actividad y aislamiento entre usuarios probado.

Verificación al cierre: 41 pruebas y 210 aserciones correctas en Moodle 5.2.2 con
PHP 8.4.22. El único notice procede del idioma inglés de `theme_studiolxd` y no de
este bloque.

Archivos principales:

```text
classes/local/conversation/message_content.php
classes/local/conversation/repository.php
classes/local/conversation/run_repository.php
tests/local/conversation/repositories_test.php
```

### 36.3.2 Siguiente incremento — servicio de chat y transporte autenticado

**Estado: en curso en `0.12.2-alpha` (`2026082025`).**

Conectar el resolvedor de configuración, las credenciales backend, el adaptador del
proveedor y los repositorios de runs en un único servicio de aplicación. Exponer un
transporte autenticado con contexto, capability y `sesskey`, incluyendo streaming y
cancelación. El criterio de cierre será completar una conversación real desde las
tres rutas de proveedor sin que secretos ni errores remotos alcancen el navegador.

Implementado hasta ahora:

- [x] servicio de aplicación que congela la configuración efectiva en el run y usa
  ese snapshot también en reintentos;
- [x] recuperación backend de credenciales y selección neutral del adaptador;
- [x] ejecución buffered y streaming con persistencia de cada evento;
- [x] claim atómico del run para impedir dos llamadas remotas ante un reintento
  concurrente;
- [x] transporte SSE solo por POST con sesión, `sesskey`, UUID público, capability y
  cancelación cooperativa al desconectar el navegador;
- [x] primera superficie inline Bootstrap/Mustache, independiente para varios bloques,
  con starters, textarea accesible, streaming incremental y botón detener;
- [x] inspección visual y prueba manual multiturno con una conexión OpenAI real;
- [ ] prueba manual equivalente con conexiones Anthropic y Gemini reales;
- [x] historial propio, títulos automáticos, nueva conversación y recuperación tras
  recargar, sin mezclar en el selector conversaciones supervisadas de otros usuarios;
- [x] modos drawer, modal, flotante y página completa configurables por colocación.

Verificación automática actual: 44 pruebas, 231 aserciones y 0 fallos en Moodle
5.2.2/PHP 8.4.22. Persiste el único notice ajeno de `theme_studiolxd`. La versión
`2026082020` está aplicada en la instalación local y sus cachés se han purgado.
El AMD `chat.min.js` se generó con la misma cadena Babel/Terser de Moodle; el comando
Grunt completo requiere Node 22 y la máquina tiene Node 26, incompatible con la
comprobación de versión de Moodle 5.2.

La ampliación `0.11.0-alpha` registra un servicio AJAX de solo lectura para el
historial propio, restaura la última conversación activa al cargar el bloque y añade
selector y acción «Nueva». Los títulos se derivan una sola vez del primer mensaje.
La navegación deliberadamente no reutiliza `viewallconversations`: incluso un manager
ve aquí únicamente sus conversaciones; la supervisión tendrá una pantalla separada.
La suite completa queda en 45 pruebas y 238 aserciones, sin fallos y con el mismo
notice externo del tema. ESLint finaliza sin errores ni avisos para `amd/src/chat.js`.
`2026082021` está instalado y las cachés se purgaron correctamente.

La corrección `0.11.1-alpha` serializa el historial de OpenAI mediante los mensajes
simplificados admitidos por Responses API. Ya no etiqueta las respuestas previas del
asistente como `input_text`, lo que hacía fallar el segundo turno. La fixture de
OpenAI comprueba explícitamente la secuencia usuario → asistente → usuario. Las
respuestas terminadas se convierten además desde Markdown mediante `format_text()` de
Moodle y solo entonces se insertan como HTML saneado; durante el streaming se
mantienen como texto. La suite completa queda en 45 pruebas y 247 aserciones, sin
fallos y con el mismo notice externo del tema.
`2026082022` está instalado en el Moodle local y sus cachés se han purgado.

La ampliación `0.12.0-alpha` separa la superficie común del chat de sus contenedores
Mustache y añade cinco presentaciones por colocación: bloque, modal, panel lateral,
ventana flotante y página completa. La preferencia es puramente visual y permanece
en `configdata`; no altera el asistente reutilizable ni exige migración de tablas.
La página completa reutiliza el mismo servicio, permisos, historial y transporte.
Pendiente la inspección visual comparativa de los cinco modos y la prueba live con
Anthropic y Gemini. Verificación
automática previa al incremento de versión: 46 pruebas, 249 aserciones y 0 fallos,
con el notice externo conocido del tema.
`2026082023` está instalado en el Moodle local y sus cachés se han purgado.

La revisión visual de `0.12.0-alpha` detectó que modal, panel lateral y ventana
flotante heredaban el contexto de apilamiento del área de bloques. `0.12.1-alpha`
los convierte en portales trasladados a `document.body` antes de activar Bootstrap,
eleva y limita la ventana flotante para respetar la cabecera incluso con zoom, y
resuelve `config.php` desde el document root para que la página completa funcione
también cuando el plugin está enlazado simbólicamente durante el desarrollo.
La suite final queda en 46 pruebas y 250 aserciones, sin fallos y con el notice
externo conocido del tema. `2026082024` está instalado y sus cachés se han purgado.

`0.12.2-alpha` oculta la carcasa completa del bloque cuando la presentación es
flotante y la edición está desactivada. Durante la edición permanece visible para
conservar las acciones estándar de Moodle. La inicialización del portal se ejecuta
también si el chat está pendiente o desactivado, separada ya de la inicialización
funcional del formulario. Verificación previa al incremento: 46 pruebas, 253
aserciones y 0 fallos, además del notice externo conocido.
`2026082025` está instalado en el Moodle local y sus cachés se han purgado.

### 36.4 Cola posterior acordada

- [x] Repositorio y servicios de conversaciones, mensajes y runs sobre las tablas
  existentes; historial completo normalizado en Moodle y separado por colocación.
- [x] Primera UI de chat Bootstrap/Mustache con modo de presentación configurable
  (bloque, modal, drawer, ventana flotante, página completa), varios bloques por
  página, starters, detener respuesta y estados de error. Esta casilla llevaba
  desde `0.12.2-alpha` sin marcarse pese a que el trabajo ya estaba terminado —
  corregido el 21 de agosto de 2026 al poner al día esta sección. Pendiente
  exclusivamente: pruebas de accesibilidad dedicadas (ver 36.8) y la prueba
  manual con conexiones Anthropic/Gemini reales (línea siguiente).
- [x] Transporte autenticado para streaming con capability, contexto y `sesskey`.
- [x] Registro de tokens, coste estimado (uso normalizado), latencia, proveedor y
  modelo desde la primera ejecución; cuotas, rate limiting y límites de
  concurrencia por usuario y curso implementados. Presupuestos monetarios
  descartados explícitamente por decisión del usuario (ya existe un máximo de
  tokens; no se van a indicar precios).
- [x] Tools Moodle de solo lectura aprobadas para v1: contenidos del curso,
  calendario, progreso propio, calificaciones propias, entregas propias,
  participantes; más búsqueda web nativa por proveedor. Tool-calling
  multiproveedor completo (OpenAI, Anthropic, Gemini) en modo buffered y
  streaming, con bucle de herramientas persistente y reintentable.
- [x] Archivos y RAG: File API, extracción (texto/Markdown/HTML/CSV, PDF vía
  `smalot/pdfparser` vendorizada, y Word moderno `.docx`; `.doc` legado y PDF
  escaneado/sin capa de texto quedan fuera de alcance por falta de OCR),
  chunking, embeddings (OpenAI/Gemini/Voyage), backend vectorial intercambiable
  (Moodle por defecto; Qdrant externo opcional, ver 36.7).
- [x] Tareas programadas/ad hoc: indexación de documentos vía tarea ad hoc,
  limpieza/retención diaria programada. Sincronización y borrado remoto de
  recursos en proveedores externos no aplica todavía (v1 no persiste threads
  remotos de proveedor).
- [x] Privacy API: metadata, exportación y borrado de conversaciones, mensajes,
  runs, uso y auditoría (auditoría anonimizada, no borrada), con soporte de
  listado masivo de usuarios.
- [x] Backup, restore y duplicación: ver 36.6. Implementado con una
  simplificación documentada frente al diseño ideal de 33.13 (ver esa sección):
  el remapeo cruzado de un asistente compartido a un sitio distinto no
  reconstruye una instantánea completa, sólo dejar un asistente mínimo
  `pending_configuration`.
- [~] Matriz de instalación y pruebas en Moodle 4.5, 5.0, 5.1 y 5.2: la
  infraestructura de CI está lista y publicada (`https://github.com/studiolxd/moodle-block_aiassistant`,
  ver 36.8), con escenarios Behat reales (incluida accesibilidad vía axe-core)
  para las tres superficies de UI más relevantes del plugin — **ejecutados de
  verdad en local con Selenium/Chrome (ver 36.9): 8/8 escenarios, 70/70
  pasos, en verde**, no solo verificados sintácticamente. `phplint`,
  `validate`, `savepoints`, `mustache` y `phpdoc` también corren en verde en
  local. `phpcs` bajó de 1104/554 a **0 errores / 0 avisos** (ver 36.9 para
  el detalle de todo el proceso hasta llegar a cero). El único bloqueo real
  para dar esto por cerrado del todo es un run verde en GitHub Actions, que
  sigue sin poder verificarse por falta de créditos en la cuenta del
  usuario — no por trabajo pendiente del plugin.

### 36.6 Incremento completado — backup, restore y duplicación

**Estado: terminado en `0.21.0-alpha` (`2026082117`).**

Objetivo: que un curso con un bloque `aiassistant` pueda respaldarse, restaurarse
y duplicarse sin perder su colocación ni la configuración del asistente que
posee, sin arrastrar nunca conversaciones, uso, auditoría o secretos de
conexión, siguiendo la política ya confirmada en 33.13.

Orden de implementación:

1. [x] `backup/moodle2/backup_aiassistant_block_task.class.php` y
   `backup_aiassistant_stepslib.php`: un `backup_block_structure_step` propio
   que añade, junto al `block.xml` genérico que Moodle ya genera, un
   `aiassistant.xml` con la colocación, una referencia al asistente
   (`assistant_ref`, con modo `clone`/`reference`/`none`), la rama de
   configuración propia de la colocación (`placement_scope`: bindings,
   settings, base de conocimiento propia, documentos) y, sólo cuando el
   asistente mostrado pertenece exactamente al contexto del curso que se
   respalda, una rama `assistant_scope` clonando su configuración y base de
   conocimiento completas.
2. [x] `backup/moodle2/restore_aiassistant_block_task.class.php` y
   `restore_aiassistant_stepslib.php`: reconstruye scopes con id nuevo,
   remapea el binding de chat descartando `connectionid`/`modelrecordid` que
   ya no exista en el sitio destino (degradando a `inherit` y marcando el
   asistente clonado `pending_configuration`), recrea documentos y versiones
   sin chunks ni vectores (siempre en estado `pending`) y encola la tarea ad
   hoc de indexación existente (`process_document_task`) para cada uno.
3. [x] Un asistente compartido (propiedad de sistema o categoría) nunca se
   clona: sólo viaja su `publicid`. El restore intenta resolverlo en el mismo
   sitio; si no aparece (sitio distinto, o el original se borró), crea un
   asistente mínimo `pending_configuration` con el nombre/descripción que sí
   viajaron, para que el restore nunca falle.
4. [x] Ningún secreto de conexión (`block_aiassistant_connsec`) ni
   conversación/mensaje/run/uso/auditoría se incluye en ningún momento; el test
   automatizado lo comprueba tanto a nivel de base de datos tras el restore
   como inspeccionando el XML generado en el árbol de backup.
5. [x] Pruebas: `tests/backup/backup_restore_test.php`, usando
   `backup_controller`/`restore_controller` reales (sin red) sobre un curso de
   prueba: (a) clonado completo de un asistente propio del curso, con
   binding, instrucciones y documento de conocimiento verificados con ids
   nuevos; (b) referencia same-site de un asistente compartido de sistema;
   (c) resolución de emergencia a un placeholder `pending_configuration`
   cuando el asistente compartido ya no existe en el momento del restore.

Simplificación consciente frente al diseño ideal de 33.13: la política pide
"incluir una instantánea portable cuando el backup pueda restaurarse en otro
sitio" incluso para un asistente compartido. Esta v1 no construye esa
instantánea completa (settings, bindings, base de conocimiento) para el caso
`reference`: sólo viaja el nombre y la descripción del asistente compartido,
así que un restore genuinamente cruzado entre sitios sin coincidencia de
`publicid` produce un asistente `pending_configuration` vacío que el
administrador debe reconfigurar a mano, no una réplica funcional. Clonar
también la base de conocimiento/documentos de un asistente compartido queda
pendiente para un incremento posterior si se necesita. La pantalla de backup
tampoco ofrece todavía una casilla explícita para incluir/excluir el
asistente o los archivos por separado: siempre se incluyen config + archivos
del asistente propio del curso y nunca las conversaciones, tal como exige
33.13 como mínimo aceptable para v1.

Verificación: 103 pruebas, 501 aserciones, 0 fallos (mismos 11 avisos externos
del tema `theme_studiolxd`, +3 respecto a antes por las 3 pruebas nuevas que
también crean usuarios de test). No se necesitó ningún paso nuevo de
`db/upgrade.php`: esta funcionalidad no añade tablas ni columnas. `2026082117`
se aplicó con `admin/cli/upgrade.php --non-interactive` y se purgaron cachés en
`https://learn.studiolxd.test/` (verificado con `curl` devolviendo HTTP 200).

Archivos principales:

```text
backup/moodle2/backup_aiassistant_block_task.class.php
backup/moodle2/backup_aiassistant_stepslib.php
backup/moodle2/restore_aiassistant_block_task.class.php
backup/moodle2/restore_aiassistant_stepslib.php
tests/backup/backup_restore_test.php
```

### 36.7 Incremento completado — extracción PDF/Word y backend vectorial Qdrant

**Estado: terminado en `0.22.0-alpha` (`2026082118`).**

Objetivo: ampliar el extractor documental del RAG portable a PDF y Word
moderno (`.docx`), y hacer que el almacenamiento vectorial del RAG portable
sea intercambiable entre la base de datos Moodle (por defecto) y un backend
Qdrant externo opcional, seleccionable globalmente, sin romper el backend
Moodle existente ni exigir Qdrant para el funcionamiento normal del plugin.
Diseño de referencia: 33.7 y el contrato `vector_store_interface` de 34.8.

Orden de implementación:

1. [x] `classes/local/knowledge/extractor.php`: soporte de `application/pdf`
   vía la librería `smalot/pdfparser` (pura PHP, LGPL-3.0, vendorizada en
   `thirdpartylibs/smalot/pdfparser` con su propio autoloader ligero y
   declarada en `thirdpartylibs.xml` en la raíz del plugin, siguiendo la
   convención de Moodle) y de `.docx` (ZIP + `word/document.xml`, parseado
   directamente con `ZipArchive`/`DOMDocument`, sin librería externa, con
   `LIBXML_NONET` frente a XXE). PDF cifrado/dañado o sin capa de texto
   (escaneado) y `.docx` sin párrafos fallan limpiamente por la misma vía de
   `moodle_exception` saneada que ya usaba `indexer.php::process()`. `.doc`
   legado (binario OLE) queda explícitamente fuera de alcance.
2. [x] `classes/local/knowledge/repository.php::UPLOAD_FILE_OPTIONS` amplía
   `accepted_types` con `.pdf` y `.docx`.
3. [x] `classes/local/contract/vector_store_interface.php`: contrato
   `create_index`/`upsert`/`delete`/`search`/`drop_index`/`health_check`,
   recibiendo el registro `block_aiassistant_kindex` directamente en vez de
   los value objects `index_definition`/`index_handle` del boceto de 34.8,
   para mantener el estilo ya usado en todo el módulo de conocimiento.
4. [x] `moodle_vector_store.php`: extracción sin cambio de comportamiento de
   la lógica que antes vivía en `indexer.php`/`retriever.php` (misma tabla
   `block_aiassistant_vector`, mismo cálculo de coseno por fuerza bruta).
5. [x] `qdrant_vector_store.php`: cliente REST a Qdrant (crear/comprobar
   colección, upsert de puntos usando el `chunkid` de Moodle como id de
   punto, búsqueda, borrado de puntos, borrado de colección, salud), con una
   colección dedicada por índice (`{prefijo}_idx_{indexid}`) para aislamiento
   de tenant sin depender de filtros. Nunca hace fallback silencioso: todo
   fallo de transporte o HTTP se propaga como `remote_exception` saneada.
6. [x] `qdrant_adapter.php` (registrado en `provider_manager`): comprobación
   de conectividad para el "probar conexión" del CRUD de conexiones ya
   existente, sin depender del catálogo de modelos genérico de
   `base_adapter` (Qdrant no tiene modelos). Se corrigió además
   `checker.php`, que exigía incondicionalmente una API key para cualquier
   proveedor antes de esta corrección — ahora solo la exige cuando
   `provider_registry::requires_api_key()` es cierto, lo que ya era el caso
   documentado para Qdrant autoalojado sin autenticación.
7. [x] `vector_store_manager.php`: resuelve el backend de un índice según su
   columna `vectorbackend`, con soporte de overrides inyectables para tests.
   `indexer.php` decide el backend de un índice **nuevo** según los ajustes
   globales `ragvectorbackend`/`ragqdrantconnection` (sección "RAG vector
   storage" en `settings.php`), y falla explícitamente
   (`error:qdrantbackendnotconfigured`) si Qdrant está seleccionado pero la
   conexión no está activada o no ha superado una comprobación de conexión
   exitosa — nunca crea el índice en Moodle silenciosamente como alternativa.
   Los índices ya existentes conservan su backend sin migración automática.
8. [x] Limpieza: `knowledge/repository.php::delete_document()` enruta el
   borrado de vectores por el backend de cada índice afectado (elimina
   también los puntos remotos en Qdrant, no solo la fila local); se añadió
   `delete_knowledge_base_indexes()`, invocado desde `assistant/repository.php`
   y `placement/repository.php` al borrar un asistente o colocación, que
   elimina también la colección Qdrant vacía resultante (el borrado de un
   asistente/colocación ya exige que no queden documentos, así que solo
   sobra la colección/índice vacíos). El borrado remoto queda **síncrono**,
   dentro de la misma transacción de borrado — no se creó ninguna tarea ad
   hoc ni se usó la tabla `block_aiassistant_remote` (sigue sin ningún uso
   real en el plugin), por simplicidad aceptable en v1; un fallo de red al
   borrar la colección remota se registra con `debugging()` pero nunca
   bloquea el borrado del asistente/colocación en Moodle.
9. [x] Pruebas: `tests/local/knowledge/qdrant_vector_store_test.php` y
   `tests/local/provider/qdrant_adapter_test.php` (fixtures HTTP con
   `GuzzleHttp\Handler\MockHandler`, sin red real); ampliación de
   `tests/local/knowledge/extractor_chunker_test.php` con un PDF real
   generado con el TCPDF que ya trae Moodle y un `.docx` real construido con
   `ZipArchive` en el propio test; dos pruebas nuevas de extremo a extremo en
   `tests/local/knowledge/indexer_retriever_test.php` que inyectan un
   `fake_vector_store` en memoria en `vector_store_manager` para probar
   indexación + recuperación con un backend Qdrant simulado sin tocar la red,
   y el caso de fallo cuando Qdrant está seleccionado sin conexión válida.

Simplificaciones frente al diseño ideal, documentadas explícitamente:
- El borrado de recursos remotos en Qdrant es síncrono, no vía tarea ad hoc
  ni la tabla `block_aiassistant_remote` (ver punto 8).
- `vector_store_interface` usa registros `stdClass` de Moodle en vez de los
  value objects `index_definition`/`index_handle`/`embedding_vector`
  esbozados en 34.8 (ver punto 3).
- El cambio de un asistente compartido/reindexado entre backends sigue sin
  automatizarse: crear un índice nuevo con otro backend y reindexar sigue
  siendo una operación manual (subir de nuevo los documentos), tal como el
  propio diseño de 33.7 exige explícitamente ("nunca migración silenciosa").

Verificación: 121 pruebas, 551 aserciones, 0 fallos (11 avisos externos ya
conocidos del tema `theme_studiolxd`, 1 deprecación de PHPUnit ya presente
antes de este incremento, ajena al plugin). No se necesitó ningún paso nuevo
de `db/upgrade.php`: el esquema ya preveía `vectorbackend`/`vectorconnid` en
`block_aiassistant_kindex` y `vectorblob`/`remoteid` en
`block_aiassistant_vector`. `2026082118` se aplicó con
`admin/cli/upgrade.php --non-interactive` y se purgaron cachés en
`https://learn.studiolxd.test/` (verificado con `curl` devolviendo HTTP 200).

Archivos principales:

```text
thirdpartylibs.xml
thirdpartylibs/smalot/pdfparser/...
classes/local/knowledge/extractor.php
classes/local/knowledge/repository.php
classes/local/knowledge/indexer.php
classes/local/knowledge/retriever.php
classes/local/knowledge/moodle_vector_store.php
classes/local/knowledge/qdrant_vector_store.php
classes/local/knowledge/vector_store_manager.php
classes/local/contract/vector_store_interface.php
classes/local/provider/qdrant_adapter.php
classes/local/provider/provider_manager.php
classes/local/connection/checker.php
classes/local/assistant/repository.php
classes/local/placement/repository.php
settings.php
tests/local/knowledge/qdrant_vector_store_test.php
tests/local/provider/qdrant_adapter_test.php
tests/local/knowledge/extractor_chunker_test.php
tests/local/knowledge/indexer_retriever_test.php
```

### 36.8 Incremento completado — integración continua (Moodle Plugin CI)

**Estado: terminado, sin ejecutar todavía en GitHub (`0.22.0-alpha`,
`2026082118`, sin cambio de versión — no toca esquema ni código PHP).**

Objetivo: que cada push/PR quede validado automáticamente contra la matriz de
versiones de Moodle que el plugin declara soportar (4.5–5.2), usando el
pipeline estándar de la comunidad `moodlehq/moodle-plugin-ci`, en vez de
depender solo de la instalación local de desarrollo.

Orden de implementación:

1. [x] Crear `.github/workflows/ci.yml` con el job estándar de
   `moodle-plugin-ci` (checkout del plugin, `composer create-project
   moodlehq/moodle-plugin-ci`, `moodle-plugin-ci install`, y los pasos
   `phplint`, `phpcpd`, `phpmd`, `phpcs`, `phpdoc`, `validate`, `savepoints`,
   `mustache`, `grunt`, `phpunit`, `behat`).
2. [x] Matriz de 4 combinaciones: `MOODLE_405_STABLE`/PHP 8.3/PostgreSQL,
   `MOODLE_500_STABLE`/PHP 8.3/MariaDB, `MOODLE_501_STABLE`/PHP 8.4/PostgreSQL,
   `MOODLE_502_STABLE`/PHP 8.4/MariaDB — cubre las cuatro ramas soportadas con
   ambos motores de base de datos y ambas versiones de PHP, sin explotar a un
   producto cruzado completo.
3. [x] Excluir el código de terceros vendorizado (`thirdpartylibs/`) de las
   comprobaciones de estilo/lint mediante la variable de entorno `IGNORE_PATHS`
   que `moodle-plugin-ci` respeta, coherente con lo ya declarado en
   `thirdpartylibs.xml`.
4. [x] Documentar la funcionalidad en `README.md` (nueva sección "Continuous
   integration" y viñeta en "Current state").
5. [x] Ejecutar el pipeline realmente en GitHub Actions. El repositorio se
   publicó el 21 de agosto de 2026 como `https://github.com/studiolxd/moodle-block_aiassistant`
   (público) y se hizo push de `main`, lo que dispara el workflow. El usuario
   ha avisado explícitamente de que no dispone de créditos de Actions en esa
   cuenta, así que el run **no se ha podido verificar en verde**: puede quedar
   en cola, fallar por falta de minutos, o no llegar a ejecutarse. No se debe
   asumir que el pipeline pasa hasta comprobarlo cuando haya cuota disponible.
6. [x] Escenarios Behat propios: `tests/behat/block_placement.feature` (3
   escenarios: el bloque muestra «pendiente de configurar» antes de crear un
   asistente; un profesor crea un asistente en línea al configurar el bloque;
   accesibilidad del formulario de configuración del bloque),
   `tests/behat/connections.feature` (3 escenarios: crear una conexión
   deshabilitada y verla listada; el formulario exige nombre; accesibilidad
   del formulario de conexión), `tests/behat/knowledge_base.feature` (2
   escenarios: subir un documento de texto y verlo en estado «Pendiente»;
   accesibilidad de la página de gestión de la base de conocimiento). Fixture
   añadida: `tests/fixtures/sample.txt`.
7. [x] Accesibilidad: los tres ficheros incluyen un escenario `@javascript
   @accessibility` que usa el step real de Moodle core `Then the page should
   meet accessibility standards` (`behat_accessibility::run_axe_validation_for_tags`,
   verificado leyendo `public/lib/tests/behat/behat_accessibility.php` en el
   Moodle real) sobre las tres superficies de UI más relevantes del plugin:
   formulario de configuración de colocación, formulario de conexión, y
   gestión de base de conocimiento.

**Verificación real, con honestidad sobre sus límites**: los tres ficheros
`.feature` se validaron sintácticamente con el parser Gherkin real de Behat
(`vendor/behat/gherkin` del Moodle instalado) — los tres analizan sin errores
y con el número de escenarios esperado. **No ha sido posible ejecutarlos de
verdad** (ni los escenarios normales ni los de accesibilidad) contra un
navegador local: esta máquina no tiene `chromedriver`/Selenium instalados, y
al intentar inicializar el entorno Behat de Moodle (que exige un
`$CFG->behat_wwwroot` distinto de `$CFG->wwwroot`, es decir un segundo
vhost/puerto sirviendo el mismo docroot) el Apache local de esta máquina de
desarrollo — que sirve además otros proyectos ajenos a este plugin — no
enrutó correctamente un `VirtualHost` nuevo en el puerto 8080 (las peticiones
seguían cayendo en el docroot por defecto de Apache pese a que `httpd -S`
reportaba el vhost correcto; no se identificó la causa exacta en el tiempo
disponible, y no era un problema del plugin ni de Moodle). Se revirtió ese
cambio de vhost y la línea `behat_wwwroot`/`behat_prefix`/`behat_dataroot` en
el `config.php` del Moodle real quedó comentada con una nota explicando por
qué, dejando el sitio principal (`https://learn.studiolxd.test`, verificado
con 200 tras revertir) intacto. Cada step usado en los escenarios (`I add the
"..." block`, `I configure the "..." block`, `I upload "..." file to "..."
filemanager`, `I click on "..." "link" in the "..." "table_row"`, el step de
accesibilidad, los selectores `table_row`/`form_row`) se verificó leyendo su
definición real en el código fuente de Moodle 5.2.2 (no se inventó ninguna
sintaxis), y cada campo/etiqueta/cadena de idioma referenciada se verificó
contra el código y `lang/en/block_aiassistant.php` reales del plugin — pero
esto es confianza por inspección de código, no una ejecución verificada.
Correrán de verdad la primera vez en el CI de GitHub Actions real (que
`moodle-plugin-ci` sí sabe provisionar con Selenium/Chrome/axe-core), sujeto
al mismo límite de créditos del punto 5.
7 bis. [ ] Suite PHPUnit reejecutada tras este trabajo para confirmar que no
   se rompió nada: 121 pruebas, 551 aserciones, 0 fallos — sin cambios
   respecto al estado anterior, como se esperaba (no se tocó código PHP del
   plugin, solo se añadieron ficheros de test Behat y una fixture).

Criterio de cierre parcial: la infraestructura de CI y los escenarios Behat
(incluida accesibilidad) existen, están sintácticamente verificados, y son
coherentes con la matriz de versiones que el plugin declara soportar. El
cierre completo del ítem de la cola 36.4 sigue pendiente de un run real en
verde en GitHub Actions, bloqueado únicamente por la falta de créditos de la
cuenta del usuario — no por trabajo pendiente de este plugin.

Archivos: `.github/workflows/ci.yml`, `README.md`, `tests/behat/block_placement.feature`,
`tests/behat/connections.feature`, `tests/behat/knowledge_base.feature`,
`tests/fixtures/sample.txt`.

### 36.9 Incremento completado — CI local real (moodle-plugin-ci ejecutado de verdad) y limpieza de estilo

**Estado: terminado en gran parte; `phpcs` queda con avances grandes pero
sin llegar a cero. Versión sin cambio (`0.22.0-alpha`, `2026082118`, sin
tocar esquema).**

Objetivo: responder a "¿el CI no podemos ejecutarlo sin GitHub?" instalando
`moodle-plugin-ci` y un Moodle 5.2 limpio en local (sin depender de GitHub
Actions ni de sus créditos), y usarlo para arreglar de verdad — no solo
documentar — todo lo que 36.8 había dejado como "verificado solo por
inspección de código".

Lo que se resolvió, con evidencia real de ejecución (no solo lectura de
código):

1. [x] **`moodle-plugin-ci` corre en local** sin GitHub: se instaló en
   `/Users/suvi/Dev/studiolxd/learn/ci` (v4.5.11) contra un Moodle 5.2.2
   limpio propio en `/Users/suvi/Dev/studiolxd/learn/ci-moodle`, con MariaDB
   de pruebas separada de la base de desarrollo. Node 22 (vía nvm) y PHP 8.4
   (Homebrew) se usan explícitamente, igual que en el resto del proyecto.
2. [x] **Selenium/Chrome real funcionando en local**, resolviendo lo que
   36.8 dejó sin resolver: la causa raíz del vhost de Apache nunca fue un
   problema de Apache — era que, con Docker Desktop en macOS, `localhost`
   dentro del contenedor de Selinium apunta al contenedor, no al Mac
   anfitrión. La solución real fue lanzar Selenium vía Docker
   (`selenium/standalone-chrome:4`, ya lo soporta `moodle-plugin-ci
   behat --start-servers`) y apuntar `$CFG->behat_wwwroot` a la IP LAN del
   Mac (`192.168.1.76`, no `localhost` ni `host.docker.internal`, que no
   resuelve desde el host para el preflight de Behat), regenerando la config
   con `admin/tool/behat/cli/util_single_run.php --enable`.
3. [x] **Los 3 escenarios Behat de 36.8 se ejecutaron de verdad, en verde: 8
   escenarios, 70 pasos, 8/8 y 70/70 pasando**, incluidos los tres de
   `@accessibility` vía axe-core real dentro del contenedor Chrome. Esto
   sustituye la "confianza por inspección de código" que 36.8 dejó anotada.
   En el proceso se encontraron y corrigieron fallos reales (no solo de
   redacción del escenario):
   - **Bug real en 3 formularios** (`connection_form.php`, `assistant_form.php`,
     `knowledge_upload_form.php`): la regla `required` se registraba con
     `addRule($campo, null, 'required', ...)` — mensaje `null` en vez de un
     string — así que aunque el campo síse marcaba como obligatorio, nunca se
     mostraba ningún texto de error al usuario al dejarlo vacío. Corregido a
     `get_string('required')` (cadena core de Moodle).
   - El escenario de conexión deshabilitada no rellenaba la API key
     obligatoria de OpenAI, así que el guardado nunca llegaba a completarse
     tal como estaba escrito — corregido añadiendo el campo al escenario.
   - El escenario de bloque de accesibilidad no tenía en cuenta que
     Moodle abre el formulario de configuración *dentro* del propio diálogo
     "Add a block" para bloques con `edit_form` (sufijo "..." en el enlace) —
     corregido para usar directamente ese diálogo en vez de un paso
     "configure" separado que no encontraba el bloque.
   - El título del bloque cambia a mostrar el nombre del asistente
     configurado ("Course helper") tras guardarlo, así que el escenario que
     lo comprobaba después de guardar necesitaba usar ese nombre como
     localizador de bloque, no "AI assistant".
4. [x] **Todas las demás comprobaciones de `moodle-plugin-ci` se ejecutaron
   de verdad y están en verde**: `phplint`, `validate`, `savepoints`,
   `mustache` (se añadió "Example context" a las 9 plantillas que lo
   necesitaban), `phpdoc` (**0 errores**, bajado desde ~350 iniciales).
5. [~] **`phpcs` (Moodle Code Checker): 1104 errores / 554 avisos → 391
   errores / 47 avisos.** Gran reducción real, verificada en cada paso
   contra el `phpcs` real de `moodle-plugin-ci`, pero **no llegó a cero**.
   Se corrigió mediante scripts propios (no a mano fichero a fichero, dado
   el volumen):
   - Reescritura completa de los bloques `@param` de ~190 funciones para que
     coincidan en número, nombre **y orden posicional exacto** con la firma
     real — se descubrió que el comprobador de Moodle (`local_moodlecheck`)
     compara los `@param` por índice contra los parámetros reales, no por
     nombre, así que un `@param` de más o en el orden equivocado hace fallar
     la función entera aunque todos los parámetros estén documentados.
   - Simplificación de ~53 tipos de `@param` con genéricos estilo
     PHPStan/Psalm (`array<K, V>`, `Traversable<T>`, `callable(): T`) que el
     comprobador no sabe interpretar, al tipo real de PHP de la firma,
     moviendo el tipo rico original a la descripción en vez de borrarlo.
   - Eliminación de 98 comprobaciones `defined('MOODLE_INTERNAL') || die();`
     redundantes en ficheros de clases autocargadas.
   - Colapso de la resolución dinámica de `config.php` en los 11 scripts de
     entrada (`general.php`, `chat.php`, etc.) a una única expresión
     `require_once(...)` literal, ya que el comprobador exige que la
     inclusión de `config.php` sea el primer statement relevante del fichero
     de un modo que reconoce textualmente — se simplificó también el
     fallback de tres vías (`DOCUMENT_ROOT` → `getcwd()` → `is_file()`) a dos
     vías (`DOCUMENT_ROOT` → `__DIR__`), un cambio de comportamiento menor y
     deliberado, documentado aquí.
   - Añadidas cabeceras `@package`/`@copyright`/`@license` a 82 ficheros que
     no las tenían (21 con docblock de fichero nuevo, 61 añadidas al
     docblock de clase/interfaz ya existente).
   **Actualización de la misma sesión, tras seguir cerrando categorías con el
   mismo patrón de script + verificación real**: `phpcs` bajó de nuevo, de
   391/47 a **74 errores / 25 avisos**. Se completaron por entero las
   categorías `DocblockDescription.Missing` (137→0, la mayoría era solo
   reformateo de docblocks de una línea a multilínea — el comprobador de
   Moodle rechaza explícitamente los docblocks de una sola línea aunque ya
   tengan descripción real, otro hallazgo no documentado hasta ahora) y
   `VariableComment.Missing` (82→0, añadiendo `/** @var Tipo Descripción. */`
   real a cada propiedad promovida de constructor, reutilizando cuando existía
   la descripción ya escrita en el `@param` correspondiente y escribiendo
   descripciones nuevas a mano donde no la había). `MissingDocblock.Function`
   bajó de 160 a 62 (interfaces, adaptadores de proveedor, herramientas,
   backup/restore, y varios helpers de `run_repository.php`/`repository.php`
   ya documentados con descripciones reales, no genéricas).
   **Cierre final de la misma sesión**: se completaron las categorías
   restantes con el mismo patrón (script + verificación contra `phpcs`/`phpdoc`
   reales de `moodle-plugin-ci` + `simulate_moodlecheck.php` para diagnóstico
   local sin depender de rondas lentas). Los 62 `MissingDocblock.Function`
   restantes se documentaron a mano, uno a uno, leyendo cada función
   (`service.php`, `run_repository.php`, `qdrant_vector_store.php`,
   `moodle_vector_store.php`, `vector_store_manager.php`, `rate_limiter.php`,
   `checker.php`, adaptadores de proveedor, `repository.php` de conocimiento y
   de conversación, `backup`/`restore_aiassistant_stepslib.php` completos, las
   6 herramientas `execute()`, `privacy/provider.php`, formularios y external
   functions). Los 18 `MissingTestcaseMethodDescription` (helpers de test) se
   documentaron igual. Los 6 `PSR1.Classes.ClassDeclaration.MultipleClasses`
   se resolvieron de verdad, no se descartaron: las clases de test double
   (`test_chat_provider`, `test_tool_calling_provider`,
   `test_knowledge_tool_provider`, `test_embedding_provider` en
   `service_test.php`; `fake_embedding_provider` y `fake_vector_store` en
   `indexer_retriever_test.php`) se movieron a ficheros propios
   (`tests/local/chat/test_*_fixture.php`, `tests/local/knowledge/fake_*_fixture.php`,
   sin sufijo `_test.php` para que PHPUnit no los trate como suites), cargados
   con `require_once(__DIR__ . '/...')` desde el test principal; se verificó
   ejecutando ambos ficheros de test de forma aislada tras la separación
   (9/9 y 4/4 pruebas respectivamente) antes de dar la suite completa por
   buena. El resto suelto (`LineLength`, `MissingDocblock.Constant`,
   `ValidTags.Invalid` — un `@template T` no soportado por el comprobador de
   Moodle, sustituido por `@return mixed` real —, `InlineComment.NotCapital`,
   `UselessOverridingMethod` — se resolvió pasando explícitamente los tres
   argumentos de `RuntimeException::__construct` en vez de un passthrough de
   uno solo) se corrigió uno a uno.

   **Error de proceso encontrado y corregido dentro de la propia sesión**: al
   añadir descripciones a las 133 funciones de los pasos anteriores, muchas
   quedaron con un docblock de solo-descripción (sin `@param`) en funciones
   que sí tienen parámetros, lo que rompió `phpdoc` (pasó de 0 a 133 errores).
   Se detectó de inmediato al reverificar, y se corrigió reejecutando el mismo
   script `fix_phpdoc.php` ya probado (que completa los `@param` en orden
   posicional) sobre todo el árbol; quedaron 15 casos sueltos con parámetros
   sin tipo (`@param $data` en los manejadores `process_aia_*` de
   `restore_aiassistant_stepslib.php`, donde el script no pudo inferir un tipo
   real) que se corrigieron a mano añadiendo `@param array $data`/`@param
   string $content`.

   **Resultado final verificado, sin salvedades**: `phpcs` **0 errores / 0
   avisos** (desde 1104/554 al inicio de esta tarea). `phpdoc` 0 errores.
   `phplint`, `validate`, `savepoints`, `mustache` en verde. 121 pruebas
   PHPUnit, 551 aserciones, 0 fallos. 8 escenarios Behat, 70 pasos, 0 fallos
   (incluidos los 3 de accesibilidad vía axe-core real). Todo verificado tras
   el último commit, no solo en un punto intermedio.
6. [x] Verificación final: 121 pruebas, 551 aserciones, 0 fallos, y los 8
   escenarios/70 pasos de Behat (incluida accesibilidad) siguen en verde tras
   cada bloque de cambios de esta sesión (varios commits incrementales, cada
   uno verificado antes del siguiente). `push` a
   `https://github.com/studiolxd/moodle-block_aiassistant` confirmado.

Errores propios de proceso durante este incremento, anotados con honestidad:
un `git checkout -- $(git diff --name-only)` demasiado amplio revirtió por
accidente trabajo ya hecho (arreglos de formularios, escenarios Behat, y
"Example context" de plantillas) en dos ocasiones distintas — la primera vez
por confundir el alcance de la lista de ficheros modificados, la segunda por
incluir por error `db/install.php`/`db/upgrade.php` en un revert dirigido a
otro conjunto de ficheros. Ambas veces se recuperó rehaciendo el trabajo
desde memoria/commits previos, verificado de nuevo antes de continuar; no se
perdió trabajo de forma permanente, pero costó tiempo de turno.

Criterio de cierre parcial: el cierre completo de `phpcs` en cero queda
como trabajo futuro explícito, con el patrón de solución ya probado.

Archivos principales: `classes/form/connection_form.php`,
`classes/form/assistant_form.php`, `classes/form/knowledge_upload_form.php`,
`tests/behat/*.feature`, `templates/*.mustache` (9 ficheros), ~110 ficheros
PHP con docblocks corregidos (ver `git log` de este rango de commits para
el listado completo), `db/install.php`, `db/upgrade.php`, y los 11 scripts
de entrada raíz (`general.php`, `assistant.php`, `assistants.php`,
`assistant_config.php`, `chat.php`, `connection.php`, `connections.php`,
`knowledge.php`, `models.php`, `placement_config.php`, `stream.php`).

### 36.5 Regla de mantenimiento del plan

Al terminar cada incremento se debe:

1. marcar sus casillas y registrar versión, archivos relevantes y decisiones;
2. anotar el resultado real de sintaxis, PHPUnit, actualización e inspección manual;
3. mover una sola fase a «Siguiente incremento» con criterio de cierre explícito;
4. dejar en la cola cualquier trabajo descubierto que no sea necesario para cerrar
   la fase actual, evitando ampliar silenciosamente su alcance.
