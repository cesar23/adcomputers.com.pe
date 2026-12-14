import os
import json
import fnmatch
import xml.dom.minidom
from pathlib import Path
from datetime import datetime


# ================================================================
#  CONFIGURACIÓN — edita solo esta sección
# ================================================================

# Ruta al repositorio/proyecto que quieres documentar
PROJECT_PATH = "."

OUTPUT_DIR = "project_structure_docs"

# ── Extensiones excluidas del árbol ─────────────────────────────
EXCLUDE_EXTENSIONS = {
    # Imágenes
    '.png', '.jpg', '.jpeg', '.gif', '.svg', '.ico', '.webp',
    '.bmp', '.tiff', '.psd', '.ai', '.eps',
    # Fuentes
    '.woff', '.woff2', '.ttf', '.eot', '.otf',
    # Vídeo / Audio
    '.mp4', '.mp3', '.wav', '.avi', '.mov', '.ogg', '.flac', '.webm',
    # Texto plano / logs / datos
    '.txt', '.log', '.csv',
        # Texto plano / logs / datos
        '.js.map', '.svg.php', '.min.css','.po','.mo','.css.map',
    # Comprimidos
    '.zip', '.rar', '.iso', '.tar', '.gz', '.7z', '.bz2',
    # Documentación binaria
    '.md', '.pdf', '.doc', '.docx', '.xls', '.xlsx',
    # Otros binarios
    '.exe', '.dll', '.so', '.bin', '.dat',
}

# ================================================================
#  REGLAS DE RUTA — estilo .gitignore  ✨ NUEVA SECCIÓN ✨
# ================================================================
# Lista ORDENADA de reglas. La última que coincide gana (igual que .gitignore).
#
#  Sin '!' → excluir ese directorio y TODO su contenido
#  Con '!' → forzar inclusión aunque una regla anterior lo excluyera
#
# Soporta:
#   • Paths relativos exactos:  "www/html/public_html/wp-content/plugins"
#   • Wildcards (fnmatch):      "www/html/public_html/wp-content/plugins/solu-*"
#   • Nombres simples:          "plugins"  (coincide en CUALQUIER nivel del árbol)
#
# Truco clave — igual que en .gitignore:
#   Para re-incluir un subdirectorio dentro de uno excluido,
#   primero excluye el padre y luego usa '!' en el hijo:
#
#       "www/html/.../plugins"              ← excluye todos los plugins
#       "!www/html/.../plugins/solu-utils"  ← pero muestra éste
#
# ⚠️  FORCE_INCLUDE_DIRS sigue teniendo prioridad absoluta sobre todo.
# ⚠️  PATH_RULES tienen prioridad sobre EXCLUDE_DIRS (salvo FORCE_INCLUDE_DIRS).
#
PATH_RULES: list[str] = [

    # ── WordPress: excluir todos los plugins salvo los propios ──────
    "www/html/public_html/wp-content/plugins",
    "!www/html/public_html/wp-content/plugins/solu-admin-utils",
    "www/html/public_html/wp-content/plugins/solu-admin-utils/vendor",
    "www/html/public_html/wp-content/plugins/solu-admin-utils/assets/admin/bootstrap-5.3.7",
    "!www/html/public_html/wp-content/plugins/solu-currencies-exchange-rate",
    "!www/html/public_html/wp-content/plugins/solu-generate-html",
    "!www/html/public_html/wp-content/plugins/solu-product-logs",

    # ── WordPress: excluir todos los themes salvo los propios ───────
    "www/html/public_html/wp-content/themes",
    "!www/html/public_html/wp-content/themes/flatsome",
    "www/html/public_html/wp-content/themes/flatsome/template-parts",
    "www/html/public_html/wp-content/themes/flatsome/languages",
    "www/html/public_html/wp-content/themes/flatsome/inc",
    "www/html/public_html/wp-content/themes/flatsome/woocomerce",
    "www/html/public_html/wp-content/themes/flatsome/assets",
    "!www/html/public_html/wp-content/themes/flatsome-child",

    # ── Añade aquí más reglas según necesites ───────────────────────
    # Ejemplo: excluir todos los mu-plugins excepto uno
    # "www/html/public_html/wp-content/mu-plugins",
    # "!www/html/public_html/wp-content/mu-plugins/mi-mu-plugin",
]

# ================================================================
#  LISTA BLANCA — prioridad absoluta sobre TODO (incluso PATH_RULES)
# ================================================================
FORCE_INCLUDE_DIRS = {
    '.docker', '.devcontainer',
    '.github', '.gitlab', '.husky',
    '.circleci', '.azure-pipelines', '.teamcity',
    'terraform', 'ansible', 'k8s', 'kubernetes', 'helm', 'charts',
    'infra', 'deploy', 'ops', 'scripts', 'envs', 'environments',
}

# ── Directorios excluidos por nombre (soporta wildcards) ────────
# PATH_RULES tienen prioridad sobre esta lista.
EXCLUDE_DIRS = {
    '.myScriptRepo',
    'node_modules', 'vendor', '.git', '.idea', '.vscode',
    'dist', 'build', '__pycache__', '.cache', 'coverage',
    '.next', '.nuxt', '.svelte-kit', 'out', '.turbo', 'tmp', 'temp',
    'project_structure_docs', 'Resources',
    'wp-admin',
    'wp-includes',
}

# ── Directorios que SE MUESTRAN pero su contenido se omite ──────
COLLAPSE_DIRS = {
    '.myScriptRepo', 'my_resource', 'Resources', 'wp-admin', 'wp-includes',
}

# ── Subcarpetas a colapsar según su carpeta padre ────────────────
# Los hijos que tengan una regla '!' en PATH_RULES NO se colapsan
# aunque aquí pongas '*'.
COLLAPSE_CHILDREN = {
    'wp-content': {'*'},
}

# ── Ficheros excluidos por nombre exacto ────────────────────────
EXCLUDE_FILES = {
    '.DS_Store', 'Thumbs.db', 'desktop.ini',
    'package-lock.json', 'yarn.lock', 'composer.lock',
}

# ── Ficheros cuyo CONTENIDO se incluye en el reporte ────────────
CONFIG_FILES_TO_SHOW = {
    # ── Docker ──────────────────────────────────────────────────
    'Dockerfile':                  'Docker — Imagen principal',
    'Dockerfile.dev':              'Docker — Imagen desarrollo',
    'Dockerfile.prod':             'Docker — Imagen producción',
    'docker-compose.yml':          'Docker Compose',
    'docker-compose.yaml':         'Docker Compose',
    'docker-compose.dev.yml':      'Docker Compose (desarrollo)',
    'docker-compose.dev.yaml':     'Docker Compose (desarrollo)',
    'docker-compose.prod.yml':     'Docker Compose (producción)',
    'docker-compose.prod.yaml':    'Docker Compose (producción)',
    'docker-compose.staging.yml':  'Docker Compose (staging)',
    'docker-compose.staging.yaml': 'Docker Compose (staging)',
    'docker-compose.override.yml': 'Docker Compose (override)',
    '.dockerignore':               'Docker — Ignore file',
    # ── CI/CD ────────────────────────────────────────────────────
    '.gitlab-ci.yml':              'GitLab CI/CD Pipeline',
    '.gitlab-ci.yaml':             'GitLab CI/CD Pipeline',
    'Jenkinsfile':                 'Jenkins Pipeline',
    '.circleci/config.yml':        'CircleCI Config',
    'azure-pipelines.yml':         'Azure DevOps Pipeline',
    'azure-pipelines.yaml':        'Azure DevOps Pipeline',
    'bitbucket-pipelines.yml':     'Bitbucket Pipelines',
    '.travis.yml':                 'Travis CI Config',
    'Makefile':                    'Makefile (automatización)',
    # ── Terraform ────────────────────────────────────────────────
    'main.tf':                     'Terraform — Main',
    'variables.tf':                'Terraform — Variables',
    'outputs.tf':                  'Terraform — Outputs',
    'providers.tf':                'Terraform — Providers',
    'backend.tf':                  'Terraform — Backend',
    'terraform.tfvars':            'Terraform — Valores de variables',
    '.terraform-version':          'Terraform — Versión requerida',
    # ── Ansible ──────────────────────────────────────────────────
    'ansible.cfg':                 'Ansible — Configuración',
    'playbook.yml':                'Ansible — Playbook principal',
    'playbook.yaml':               'Ansible — Playbook principal',
    'inventory':                   'Ansible — Inventario',
    'hosts':                       'Ansible — Hosts',
    'requirements.yml':            'Ansible — Galaxy Requirements',
    # ── Kubernetes ───────────────────────────────────────────────
    'skaffold.yaml':               'Skaffold (dev en K8s)',
    'skaffold.yml':                'Skaffold (dev en K8s)',
    'kustomization.yaml':          'Kustomize — Overlay config',
    'kustomization.yml':           'Kustomize — Overlay config',
    # ── PHP / JS ─────────────────────────────────────────────────
    'composer.json':               'Composer (PHP dependencies)',
    'package.json':                'NPM Package',
    'webpack.config.js':           'Webpack Config',
    'vite.config.js':              'Vite Config',
    'vite.config.ts':              'Vite Config (TS)',
    'tsconfig.json':               'TypeScript Config',
    '.eslintrc.js':                'ESLint Config',
    '.eslintrc.json':              'ESLint Config',
    # ── Java ─────────────────────────────────────────────────────
    'pom.xml':                     'Maven POM',
    'application.yml':             'Spring Application Config',
    'application.yaml':            'Spring Application Config',
    # ── Variables de entorno ─────────────────────────────────────
    '.env':                        'Environment Variables',
    '.env.example':                'Environment Variables (example)',
    '.env.local':                  'Environment Variables (local)',
    '.env.production':             'Environment Variables (production)',
    '.env.development':            'Environment Variables (development)',
    '.env.staging':                'Environment Variables (staging)',
}


# ================================================================
#  GENERADOR — no es necesario editar más abajo
# ================================================================

class ProjectStructureGenerator:

    def __init__(self):
        self.project_path = Path(PROJECT_PATH)
        self.output_dir   = Path(OUTPUT_DIR)
        self.output_dir.mkdir(exist_ok=True)

        # Preprocesar PATH_RULES una sola vez
        self._parsed_rules: list[tuple[bool, str]] = []   # (negate, pattern)
        for rule in PATH_RULES:
            negate = rule.startswith('!')
            pattern = rule[1:] if negate else rule
            self._parsed_rules.append((negate, pattern.rstrip('/').replace('\\', '/')))

    # ─── HELPERS DE COINCIDENCIA ─────────────────────────────────

    def _matches_any(self, name: str, patterns: set) -> bool:
        for pattern in patterns:
            if fnmatch.fnmatch(name, pattern):
                return True
        return False

    def _rel(self, path: Path) -> str:
        """Path relativo al proyecto, con barras '/' (multiplataforma)."""
        return str(path.relative_to(self.project_path)).replace('\\', '/')

    # ─── MOTOR DE PATH_RULES (estilo .gitignore) ─────────────────

    def _eval_path_rules(self, rel_path: str) -> str | None:
        """
        Evalúa PATH_RULES contra un path relativo (con '/').
        Devuelve: 'exclude' | 'include' | None (sin regla aplicable).
        La ÚLTIMA regla que coincida gana.

        Una regla coincide si:
          • el path ES exactamente el patrón, o
          • el path está DENTRO del patrón (empieza por 'patron/'), o
          • fnmatch lo cubre.
        """
        result = None
        for negate, pattern in self._parsed_rules:
            matched = (
                rel_path == pattern
                or rel_path.startswith(pattern + '/')
                or fnmatch.fnmatch(rel_path, pattern)
                or fnmatch.fnmatch(rel_path, pattern + '/*')
            )
            if matched:
                result = 'include' if negate else 'exclude'
        return result

    def _has_forced_children(self, rel_path: str) -> bool:
        """
        True si existe alguna regla '!' cuyo patrón está DENTRO de rel_path.
        Permite descender en un directorio excluido para mostrar sus hijos re-incluidos.
        """
        prefix = rel_path.rstrip('/') + '/'
        for negate, pattern in self._parsed_rules:
            if not negate:
                continue
            # El patrón apunta a algo dentro de rel_path
            if pattern.startswith(prefix):
                return True
            # Wildcard: el patrón podría caer bajo rel_path
            # (comprobación heurística: si la parte fija del patrón empieza por prefix)
            base = pattern.split('*')[0].split('?')[0]
            if base.startswith(prefix):
                return True
        return False

    # ─── FILTROS DE DIRECTORIO ───────────────────────────────────

    def _exclude_dir(self, name: str, rel_path: str = '') -> bool:
        """
        True → carpeta omitida completamente del árbol y del escaneo.

        Prioridad:
          1. FORCE_INCLUDE_DIRS         → nunca excluir
          2. PATH_RULES (include '!')   → nunca excluir
          3. PATH_RULES (exclude)       → excluir (salvo que tenga hijos re-incluidos)
          4. EXCLUDE_DIRS               → excluir por nombre
          5. Carpetas ocultas           → excluir
        """
        # 1. Lista blanca absoluta
        if name in FORCE_INCLUDE_DIRS:
            return False

        # 2 & 3. PATH_RULES sobre el path completo
        if rel_path:
            rule = self._eval_path_rules(rel_path)
            if rule == 'include':
                return False
            if rule == 'exclude':
                # Excluir solo si no hay hijos re-incluidos que requieran descender
                return not self._has_forced_children(rel_path)

        # 4. Exclusión por nombre
        if self._matches_any(name, EXCLUDE_DIRS):
            return True

        # 5. Carpetas ocultas no en lista blanca
        if name.startswith('.'):
            return True

        return False

    def _collapse_dir(self, name: str) -> bool:
        return self._matches_any(name, COLLAPSE_DIRS)

    def _collapse_by_parent(self, name: str, parent: str, child_rel: str = '') -> bool:
        """
        True → carpeta aparece como [contenido omitido].

        NO colapsar si:
          - el propio directorio tiene una regla '!' (include directo), o
          - tiene hijos re-incluidos con '!' que requieren descender en él.
        """
        if parent not in COLLAPSE_CHILDREN:
            return False
        if child_rel:
            # Regla directa de include ('!')
            if self._eval_path_rules(child_rel) == 'include':
                return False
            # Hijos re-incluidos dentro: necesitamos descender para mostrarlos
            if self._has_forced_children(child_rel):
                return False
        return self._matches_any(name, COLLAPSE_CHILDREN[parent])

    def _exclude_file(self, name: str) -> bool:
        if name in EXCLUDE_FILES:
            return True
        ext = Path(name).suffix.lower()
        if ext in EXCLUDE_EXTENSIONS:
            return True
        if name.startswith('.') and name not in CONFIG_FILES_TO_SHOW:
            return True
        return False

    # ─── ÁRBOL ASCII ─────────────────────────────────────────────

    def _build_tree(self,
                    path: Path,
                    prefix: str = "",
                    is_last: bool = True,
                    parent: str = "") -> list[str]:
        lines = []
        connector = "└── " if is_last else "├── "
        rel_path  = self._rel(path)

        # Colapso por COLLAPSE_DIRS
        if self._collapse_dir(path.name):
            lines.append(f"{prefix}{connector}{path.name}/  [contenido omitido]")
            return lines

        # Colapso por COLLAPSE_CHILDREN (respeta '!' de PATH_RULES)
        if self._collapse_by_parent(path.name, parent, rel_path):
            lines.append(f"{prefix}{connector}{path.name}/  [contenido omitido]")
            return lines

        lines.append(f"{prefix}{connector}{path.name}/")
        child_prefix = prefix + ("    " if is_last else "│   ")

        try:
            entries = sorted(path.iterdir(), key=lambda p: (p.is_file(), p.name.lower()))
        except PermissionError:
            lines.append(f"{child_prefix}└── [sin permiso de lectura]")
            return lines

        dirs = [
            e for e in entries
            if e.is_dir() and not self._exclude_dir(e.name, self._rel(e))
        ]
        files = [
            e for e in entries
            if e.is_file() and not self._exclude_file(e.name)
        ]
        children = dirs + files

        for i, child in enumerate(children):
            last = (i == len(children) - 1)
            if child.is_dir():
                lines.extend(self._build_tree(child, child_prefix, last, parent=path.name))
            else:
                c = "└── " if last else "├── "
                lines.append(f"{child_prefix}{c}{child.name}")

        return lines

    def _tree_string(self) -> str:
        lines = [f"{self.project_path.name}/"]
        try:
            entries = sorted(self.project_path.iterdir(),
                             key=lambda p: (p.is_file(), p.name.lower()))
        except PermissionError:
            return "[sin permiso de lectura]"

        dirs = [
            e for e in entries
            if e.is_dir() and not self._exclude_dir(e.name, self._rel(e))
        ]
        files = [e for e in entries if e.is_file() and not self._exclude_file(e.name)]
        children = dirs + files

        for i, child in enumerate(children):
            last = (i == len(children) - 1)
            c = "└── " if last else "├── "
            if child.is_dir():
                rel = self._rel(child)
                if self._collapse_dir(child.name):
                    lines.append(f"{c}{child.name}/  [contenido omitido]")
                else:
                    lines.extend(self._build_tree(child, "", last, parent=""))
            else:
                lines.append(f"{c}{child.name}")

        return "\n".join(lines)

    # ─── ESTADÍSTICAS ────────────────────────────────────────────

    def _collect_stats(self) -> dict:
        stats = {
            "total_dirs":     0,
            "total_files":    0,
            "excluded_dirs":  [],
            "collapsed_dirs": [],
            "path_rule_excluded":  [],
            "path_rule_included":  [],
            "extensions":     {},
        }

        for root, dirs, files in os.walk(self.project_path):
            root_path   = Path(root)
            parent_name = root_path.name

            for d in dirs:
                child_path = root_path / d
                try:
                    rel = self._rel(child_path)
                except ValueError:
                    rel = d

                rule = self._eval_path_rules(rel)

                if self._exclude_dir(d, rel):
                    stats["excluded_dirs"].append(rel)
                    if rule == 'exclude':
                        stats["path_rule_excluded"].append(rel)
                elif rule == 'include':
                    stats["path_rule_included"].append(rel)
                elif self._collapse_dir(d) or self._collapse_by_parent(d, parent_name, rel):
                    stats["collapsed_dirs"].append(rel)

            # Filtrar dirs para que os.walk no descienda en excluidos
            dirs[:] = [
                d for d in dirs
                if not self._exclude_dir(d, self._rel(root_path / d))
                and not self._collapse_dir(d)
                and not self._collapse_by_parent(d, parent_name, self._rel(root_path / d))
            ]
            stats["total_dirs"] += len(dirs)

            for f in files:
                if not self._exclude_file(f):
                    stats["total_files"] += 1
                    ext = Path(f).suffix.lower() or "(sin extensión)"
                    stats["extensions"][ext] = stats["extensions"].get(ext, 0) + 1

        return stats

    # ─── LECTURA DE FICHEROS DE CONFIGURACIÓN ────────────────────

    def _read_config_file(self, file_path: Path) -> str:
        try:
            raw = file_path.read_text(encoding="utf-8")
        except Exception as e:
            return f"[Error al leer: {e}]"

        ext  = file_path.suffix.lower()
        name = file_path.name

        if ext == ".json":
            try:
                return json.dumps(json.loads(raw), indent=2, ensure_ascii=False)
            except Exception:
                return raw

        if ext == ".xml":
            try:
                dom = xml.dom.minidom.parseString(raw.encode("utf-8"))
                return dom.toprettyxml(indent="  ")
            except Exception:
                return raw

        if name.startswith(".env"):
            lines_out = []
            for line in raw.splitlines():
                stripped = line.strip()
                if "=" in stripped and not stripped.startswith("#"):
                    key = stripped.split("=", 1)[0]
                    lines_out.append(f"{key}=***")
                else:
                    lines_out.append(line)
            return "\n".join(lines_out)

        return raw

    def _lang_for(self, file_path: Path) -> str:
        ext_map = {
            ".json":  "json",
            ".js":    "javascript",
            ".ts":    "typescript",
            ".xml":   "xml",
            ".yml":   "yaml",
            ".yaml":  "yaml",
            ".env":   "dotenv",
            ".tf":    "hcl",
            ".tfvars":"hcl",
            ".sh":    "bash",
            ".cfg":   "ini",
        }
        name = file_path.name
        if name.startswith(".env"):
            return "dotenv"
        if name.startswith("Dockerfile"):
            return "dockerfile"
        if name in {"Jenkinsfile", "Makefile", "inventory", "hosts",
                    "playbook.yml", "playbook.yaml", "ansible.cfg"}:
            return {"Jenkinsfile": "groovy", "Makefile": "makefile",
                    "inventory": "ini", "hosts": "ini",
                    "playbook.yml": "yaml", "playbook.yaml": "yaml",
                    "ansible.cfg": "ini"}.get(name, "")
        return ext_map.get(file_path.suffix.lower(), "")

    def _config_files_section(self) -> str:
        found = []
        for filename, label in CONFIG_FILES_TO_SHOW.items():
            fpath = self.project_path / filename
            if not fpath.exists():
                continue
            content = self._read_config_file(fpath)
            lang    = self._lang_for(fpath)
            found.append(
                f"### `{filename}` — _{label}_\n\n"
                f"```{lang}\n{content}\n```\n"
            )

        if not found:
            return (
                "\n## Ficheros de configuración\n\n"
                "_No se encontró ningún fichero de configuración conocido en la raíz._\n\n---\n"
            )

        body = "\n---\n\n".join(found)
        return f"\n## Ficheros de configuración\n\n{body}\n---\n"

    # ─── MARKDOWN FINAL ──────────────────────────────────────────

    def _build_markdown(self) -> str:
        print("  Generando árbol...")
        tree           = self._tree_string()
        print("  Recopilando estadísticas...")
        stats          = self._collect_stats()
        print("  Leyendo ficheros de configuración...")
        config_section = self._config_files_section()

        ext_rows = "\n".join(
            f"| `{ext}` | {count} |"
            for ext, count in sorted(stats["extensions"].items(), key=lambda x: -x[1])
        )

        excluded_list = "\n".join(
            f"- `{d}`" for d in sorted(stats["excluded_dirs"])
        ) or "_Ninguno detectado_"

        collapsed_list = "\n".join(
            f"- `{d}`" for d in sorted(stats["collapsed_dirs"])
        ) or "_Ninguno detectado_"

        path_rules_excluded = "\n".join(
            f"- `{d}`" for d in sorted(stats["path_rule_excluded"])
        ) or "_Ninguno_"

        path_rules_included = "\n".join(
            f"- `{d}`" for d in sorted(stats["path_rule_included"])
        ) or "_Ninguno_"

        # Resumen de PATH_RULES activas
        rules_summary = "\n".join(
            f"- {'`!` incluir' if n else '`  ` excluir'}  →  `{p}`"
            for n, p in self._parsed_rules
        ) or "_No hay reglas de ruta configuradas_"

        collapse_children_note = "\n".join(
            f"- `{parent}/` → hijos colapsados con patrón: "
            + ", ".join(f"`{p}`" for p in sorted(patterns))
            + " _(los re-incluidos por `!` en PATH_RULES se muestran completos)_"
            for parent, patterns in COLLAPSE_CHILDREN.items()
        ) or "_Ninguno configurado_"

        force_include_note = ", ".join(f"`{d}`" for d in sorted(FORCE_INCLUDE_DIRS))

        return f"""# Estructura del Proyecto: {self.project_path.name}

**Ruta:** `{self.project_path.resolve()}`
**Generado:** {datetime.now().strftime('%Y-%m-%d %H:%M:%S')}
**Directorios escaneados:** {stats['total_dirs']}
**Ficheros incluidos:** {stats['total_files']}

> **Directorios forzados a incluir (lista blanca):** {force_include_note}
> **Directorios omitidos completamente:** `node_modules`, `vendor`, `.git`, `dist`, `build`...
> **Directorios colapsados** (visibles pero sin contenido): `my_resource`...
> **Subcarpetas colapsadas por padre:** {collapse_children_note}
> **Extensiones omitidas:** imágenes, fuentes, vídeo, audio, `.txt`, `.log`, `.csv`, `.zip`, `.rar`, `.iso`, `.md`...

---

## Árbol de directorios y ficheros

```
{tree}
```

---
{config_section}
## Resumen de extensiones presentes

| Extensión | Ficheros |
|-----------|:--------:|
{ext_rows}

---

## PATH_RULES activas (estilo .gitignore)

{rules_summary}

### Directorios excluidos por PATH_RULES

{path_rules_excluded}

### Directorios re-incluidos por PATH_RULES (`!`)

{path_rules_included}

---

## Directorios excluidos completamente

{excluded_list}

---

## Directorios colapsados (contenido omitido)

{collapsed_list}

---

_Generado con `generate_docs_estruct_project.py`_
"""

    # ─── PUNTO DE ENTRADA ────────────────────────────────────────

    def generate(self):
        if not self.project_path.exists():
            print(f"\nERROR: Ruta no encontrada → {self.project_path.resolve()}")
            return

        print(f"\nProyecto : {self.project_path.name}")
        print(f"Salida   : {self.output_dir}/\n")

        content     = self._build_markdown()
        output_file = self.output_dir / f"{self.project_path.name}_structure.md"
        output_file.write_text(content, encoding="utf-8")

        print(f"\n✓ Fichero generado : {output_file}")
        print(f"  Líneas totales   : {content.count(chr(10)) + 1}")


# ================================================================
if __name__ == "__main__":
    ProjectStructureGenerator().generate()

    print("\n" + "=" * 60)
    print("¡Proceso completado!")
    print(f"El fichero .md está en: {OUTPUT_DIR}/")
    print("=" * 60)