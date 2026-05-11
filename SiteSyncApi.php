<?php

namespace ProcessWire;

require_once __DIR__ . '/SiteSyncGitHub.php'; // SiteSyncException

/**
 * SiteSync Schema-API – action dispatcher.
 *
 * Backs the POST /sitesync-api/ endpoint. Each call is a single structured
 * operation against the live PW installation: create/update/delete a field,
 * a template, a page. Whitelist of ten actions, no eval, no arbitrary PHP.
 *
 * Validation errors throw SiteSyncException; the calling endpoint maps that
 * to HTTP 422. Unexpected throwables propagate to HTTP 500.
 */
class SiteSyncApi extends Wire {

    /** @var SiteSync */
    protected $module;

    public function __construct(SiteSync $module) {
        $this->module = $module;
    }

    /**
     * Dispatch an action with params. Returns the action's result array on
     * success, throws SiteSyncException on validation/business errors.
     */
    public function dispatch(string $action, array $params): array {
        $allowed = [
            'field.create'    => 'fieldCreate',
            'field.update'    => 'fieldUpdate',
            'field.delete'    => 'fieldDelete',
            'field.assign'    => 'fieldAssign',
            'field.unassign'  => 'fieldUnassign',
            'template.create' => 'templateCreate',
            'template.update' => 'templateUpdate',
            'template.delete' => 'templateDelete',
            'page.create'     => 'pageCreate',
            'page.update'     => 'pageUpdate',
        ];
        if (!isset($allowed[$action])) {
            throw new SiteSyncException("Unknown action: {$action}");
        }
        $method = $allowed[$action];
        return $this->$method($params);
    }

    // =========================================================================
    // Field actions
    // =========================================================================

    protected function fieldCreate(array $p): array {
        $this->requireParams($p, ['name', 'type']);
        $name = $this->sanitizeName($p['name']);
        if ($this->wire('fields')->get($name)) {
            throw new SiteSyncException("Field '{$name}' already exists");
        }

        $type = (string)$p['type'];
        $fqcn = strpos($type, '\\') === false ? "\\ProcessWire\\{$type}" : $type;
        if (!class_exists($fqcn)) {
            throw new SiteSyncException("Unknown fieldtype: {$type}");
        }
        $typeModule = $this->wire('modules')->get($type);
        if (!$typeModule) {
            throw new SiteSyncException("Fieldtype module not installable: {$type}");
        }

        $field = $this->wire(new Field());
        $field->type = $typeModule;
        $field->name = $name;
        $field->label = $p['label'] ?? $name;
        if (isset($p['description'])) $field->description = (string)$p['description'];
        if (isset($p['tags']))        $field->tags        = (string)$p['tags'];
        $this->applySettings($field, $p['settings'] ?? null);
        $field->save();

        return ['id' => (int)$field->id, 'name' => $field->name];
    }

    protected function fieldUpdate(array $p): array {
        $this->requireParams($p, ['name']);
        $field = $this->resolveField($p['name']);

        if (isset($p['label']))       $field->label       = (string)$p['label'];
        if (isset($p['description'])) $field->description = (string)$p['description'];
        if (isset($p['tags']))        $field->tags        = (string)$p['tags'];
        $this->applySettings($field, $p['settings'] ?? null);
        $field->save();

        return ['id' => (int)$field->id, 'name' => $field->name];
    }

    protected function fieldDelete(array $p): array {
        $this->requireParams($p, ['name']);
        $field = $this->resolveField($p['name']);
        $force = !empty($p['force']);

        $assignments = [];
        foreach ($this->wire('templates') as $tpl) {
            if ($tpl->fieldgroup->hasField($field)) $assignments[] = $tpl->name;
        }
        if (!empty($assignments) && !$force) {
            throw new SiteSyncException(sprintf(
                "Field '%s' is assigned to template(s): %s. Pass force=true to remove the assignments before deleting.",
                $field->name, implode(', ', $assignments)
            ));
        }
        if ($force) {
            foreach ($assignments as $tn) {
                $tpl = $this->wire('templates')->get($tn);
                $tpl->fieldgroup->remove($field);
                $tpl->fieldgroup->save();
            }
        }

        $name = $field->name;
        $this->wire('fields')->delete($field);
        return ['deleted' => $name, 'unassigned_from' => $assignments];
    }

    protected function fieldAssign(array $p): array {
        $this->requireParams($p, ['field', 'templates']);
        $field = $this->resolveField($p['field']);
        $targets = $this->resolveTemplates($p['templates']);

        $assigned = [];
        foreach ($targets as $tpl) {
            if (!$tpl->fieldgroup->hasField($field)) {
                $tpl->fieldgroup->add($field);
                $tpl->fieldgroup->save();
                $assigned[] = $tpl->name;
            }
        }
        return ['field' => $field->name, 'assigned_to' => $assigned];
    }

    protected function fieldUnassign(array $p): array {
        $this->requireParams($p, ['field', 'templates']);
        $field = $this->resolveField($p['field']);
        $targets = $this->resolveTemplates($p['templates']);

        $unassigned = [];
        foreach ($targets as $tpl) {
            if ($tpl->fieldgroup->hasField($field)) {
                $tpl->fieldgroup->remove($field);
                $tpl->fieldgroup->save();
                $unassigned[] = $tpl->name;
            }
        }
        return ['field' => $field->name, 'unassigned_from' => $unassigned];
    }

    // =========================================================================
    // Template actions
    // =========================================================================

    protected function templateCreate(array $p): array {
        $this->requireParams($p, ['name']);
        $name = $this->sanitizeName($p['name']);
        if ($this->wire('templates')->get($name)) {
            throw new SiteSyncException("Template '{$name}' already exists");
        }

        // Fieldgroup mit gleichem Namen anlegen — PW-Konvention.
        $fg = $this->wire(new Fieldgroup());
        $fg->name = $name;

        // Title-Feld ist für jede Page erforderlich.
        $title = $this->wire('fields')->get('title');
        if ($title) $fg->add($title);

        if (isset($p['fields']) && is_array($p['fields'])) {
            foreach ($p['fields'] as $fn) {
                $f = $this->wire('fields')->get($fn);
                if (!$f) {
                    throw new SiteSyncException("Cannot assign unknown field to new template: {$fn}");
                }
                if (!$fg->hasField($f)) $fg->add($f);
            }
        }
        $fg->save();

        $tpl = $this->wire(new Template());
        $tpl->name = $name;
        $tpl->fieldgroup = $fg;
        if (isset($p['label'])) $tpl->label = (string)$p['label'];
        $this->applySettings($tpl, $p['settings'] ?? null);
        $tpl->save();

        return ['id' => (int)$tpl->id, 'name' => $tpl->name];
    }

    protected function templateUpdate(array $p): array {
        $this->requireParams($p, ['name']);
        $tpl = $this->resolveTemplate($p['name']);
        if (isset($p['label'])) $tpl->label = (string)$p['label'];
        $this->applySettings($tpl, $p['settings'] ?? null);
        $tpl->save();
        return ['id' => (int)$tpl->id, 'name' => $tpl->name];
    }

    protected function templateDelete(array $p): array {
        $this->requireParams($p, ['name']);
        $tpl = $this->resolveTemplate($p['name']);
        $force = !empty($p['force']);

        $count = $this->wire('pages')->count("template={$tpl->name}, include=all");
        if ($count > 0 && !$force) {
            throw new SiteSyncException(sprintf(
                "Template '%s' has %d page(s). Pass force=true to delete those pages first.",
                $tpl->name, $count
            ));
        }
        if ($force && $count > 0) {
            foreach ($this->wire('pages')->find("template={$tpl->name}, include=all") as $page) {
                $this->wire('pages')->delete($page, true);
            }
        }

        $name = $tpl->name;
        $fg = $tpl->fieldgroup;
        $this->wire('templates')->delete($tpl);
        if ($fg) {
            try { $this->wire('fieldgroups')->delete($fg); } catch (\Throwable $e) { /* ignore */ }
        }
        return ['deleted' => $name, 'pages_deleted' => $force ? $count : 0];
    }

    // =========================================================================
    // Page actions
    // =========================================================================

    protected function pageCreate(array $p): array {
        $this->requireParams($p, ['parent', 'template', 'name']);

        $parent = $this->resolvePage($p['parent']);
        if (!$parent || !$parent->id) {
            throw new SiteSyncException("Parent page not found: {$p['parent']}");
        }
        $tpl = $this->resolveTemplate($p['template']);

        $page = $this->wire(new Page());
        $page->template = $tpl;
        $page->parent = $parent;
        $page->name = $this->wire('sanitizer')->pageName($p['name'], true);
        if (isset($p['title'])) $page->title = (string)$p['title'];

        if (isset($p['fields']) && is_array($p['fields'])) {
            foreach ($p['fields'] as $k => $v) {
                $page->set($k, $v);
            }
        }
        $page->save();
        return ['id' => (int)$page->id, 'path' => $page->path];
    }

    protected function pageUpdate(array $p): array {
        if (empty($p['id']) && empty($p['selector'])) {
            throw new SiteSyncException("Either 'id' or 'selector' is required");
        }
        if (empty($p['fields']) || !is_array($p['fields'])) {
            throw new SiteSyncException("'fields' (object of field => value) is required");
        }

        if (!empty($p['id'])) {
            $page = $this->wire('pages')->get((int)$p['id']);
            if (!$page->id) throw new SiteSyncException("Page not found: id={$p['id']}");
            $pages = [$page];
        } else {
            $found = $this->wire('pages')->find($p['selector']);
            // Mass-update guard – avoid an accidental sweep.
            if ($found->count() > 25 && empty($p['confirm'])) {
                throw new SiteSyncException(sprintf(
                    "Selector matches %d pages. Pass confirm=true in params to proceed with a mass update.",
                    $found->count()
                ));
            }
            $pages = iterator_to_array($found);
        }

        $updated = [];
        foreach ($pages as $page) {
            foreach ($p['fields'] as $k => $v) {
                $page->set($k, $v);
            }
            $page->save();
            $updated[] = (int)$page->id;
        }
        return ['updated' => $updated, 'count' => count($updated)];
    }

    // =========================================================================
    // Helpers
    // =========================================================================

    protected function requireParams(array $p, array $keys): void {
        foreach ($keys as $k) {
            if (!array_key_exists($k, $p) || $p[$k] === '' || $p[$k] === null) {
                throw new SiteSyncException("Missing required parameter: {$k}");
            }
        }
    }

    protected function sanitizeName(string $name): string {
        $clean = $this->wire('sanitizer')->fieldName($name);
        if ($clean === '') {
            throw new SiteSyncException("Empty or invalid name after sanitization: {$name}");
        }
        return $clean;
    }

    protected function resolveField(string $name): Field {
        $clean = $this->sanitizeName($name);
        $field = $this->wire('fields')->get($clean);
        if (!$field) throw new SiteSyncException("Field not found: {$clean}");
        return $field;
    }

    protected function resolveTemplate(string $name): Template {
        $clean = $this->sanitizeName($name);
        $tpl = $this->wire('templates')->get($clean);
        if (!$tpl) throw new SiteSyncException("Template not found: {$clean}");
        return $tpl;
    }

    protected function resolvePage($spec): Page {
        if (is_int($spec) || (is_string($spec) && ctype_digit($spec))) {
            return $this->wire('pages')->get((int)$spec);
        }
        return $this->wire('pages')->get((string)$spec);
    }

    /**
     * Resolve a templates spec to a list of Template objects. Accepts an
     * array of names, or the literal string "*" for "every non-system,
     * non-internal template" (admin / role / user / language stay safe).
     */
    protected function resolveTemplates($spec): array {
        if ($spec === '*' || $spec === ['*']) {
            $out = [];
            foreach ($this->wire('templates') as $t) {
                if ($t->flags & Template::flagSystem) continue;
                $out[] = $t;
            }
            return $out;
        }
        if (!is_array($spec)) {
            throw new SiteSyncException("'templates' must be an array of names or the string '*'");
        }
        $out = [];
        foreach ($spec as $tn) {
            $out[] = $this->resolveTemplate((string)$tn);
        }
        return $out;
    }

    /**
     * Apply a settings dictionary to a Field/Template/etc. via the standard
     * WireData property setter. Whitelist would be safer but excludes the
     * Fieldtype-specific properties; relying on WireData's own validation
     * keeps the action set small enough to enumerate in the concept doc.
     */
    protected function applySettings($obj, $settings): void {
        if (!is_array($settings)) return;
        foreach ($settings as $k => $v) {
            $obj->set($k, $v);
        }
    }
}
