<?php

namespace ProcessWire;

/**
 * Configuration for the SiteSync module
 */
class SiteSyncConfig extends ModuleConfig {

    public function getDefaults(): array {
        return [
            'github_token' => '',
            'use_gitsync_token' => 0,
            'repo_url' => '',
            'active_branch' => '',
            'last_commit_sha' => '',
            'last_synced' => '',
            'webhook_active' => false,
            'webhook_secret' => '',
            'webhook_held_back' => '',
            'last_refresh_error' => '',
            'auto_deploy_on_push' => 1,
            'protected_branches' => "live-stable\nmain\nproduction",
            'path_allowlist' => "templates/**\nmodules/**\nclasses/**\ncontent/**\nRockMigrations/**\nready.php\ninit.php\nfinished.php\n*.php",
            'path_denylist' => "assets/**\nconfig.php\nconfig-*.php\ninstall.php\n.htaccess\nsessions/**\nlogs/**\ncache/**\nbackups/**\ntemplates/admin.php",
            'pre_deploy_hook' => '',
            'post_deploy_hook' => '',
            'enable_snapshots' => 1,
            'snapshot_retention' => 5,
            'switch_history' => '[]',
        ];
    }

    public function getInputfields(): InputfieldWrapper {
        $inputfields = parent::getInputfields();

        // ---------------------------------------------------------------
        // Fieldset: GitHub Connection
        // ---------------------------------------------------------------
        /** @var InputfieldFieldset $fs */
        $fs = $this->wire('modules')->get('InputfieldFieldset');
        $fs->label = $this->_('GitHub Connection');
        $fs->icon = 'github';
        $fs->collapsed = Inputfield::collapsedNo;

        $gitSyncInstalled = $this->wire('modules')->isInstalled('GitSync');

        // Token field – always added. Hidden via showIf while the GitSync
        // fallback checkbox is ticked (checkbox state is reliably evaluated
        // by PW's showIf JS, unlike a password input's value).
        /** @var InputfieldText $f */
        $f = $this->wire('modules')->get('InputfieldText');
        $f->attr('name', 'github_token');
        $f->label = $this->_('GitHub Personal Access Token');
        $f->description = $this->_('Required for private repositories and higher API rate limits (5000/hour vs 60/hour).');
        $f->notes = $this->_('Create a fine-grained token at GitHub > Settings > Developer settings > Personal access tokens. Grant read-only access to "Contents" for the configured repository.');
        $f->attr('type', 'password');
        $f->attr('autocomplete', 'off');
        $f->columnWidth = 100;
        if ($gitSyncInstalled) $f->showIf = 'use_gitsync_token=0';
        $fs->add($f);

        // GitSync-token-fallback checkbox – only meaningful if GitSync exists.
        // The field above hides itself via showIf when this is checked, and
        // SiteSync::resolveGitHubToken() makes the own token win whenever it
        // is non-empty, so leaving both visible side-by-side at the same time
        // is harmless from a behavior standpoint.
        if ($gitSyncInstalled) {
            /** @var InputfieldCheckbox $f */
            $f = $this->wire('modules')->get('InputfieldCheckbox');
            $f->attr('name', 'use_gitsync_token');
            $f->label = $this->_('Use GitSync token');
            $f->label2 = $this->_('Reuse the GitHub token configured in the GitSync module.');
            $f->description = $this->_('GitSync is installed on this site. Enable this to avoid maintaining the same token in two modules. Your own token (above) always takes precedence when set.');
            $f->columnWidth = 100;
            $fs->add($f);

            // Bidirectional show/hide between the token input and the
            // GitSync-fallback checkbox. PW's built-in showIf reliably
            // hides the token input when the checkbox is ticked (because
            // a checkbox value is easy to evaluate at first paint), but
            // the reverse direction — hide the checkbox while the token
            // password input has a value — needs JS: showIf cannot read
            // a password input's value on initial render. The snippet
            // listens to input events on the token field and toggles the
            // checkbox's wrapper visibility live.
            /** @var InputfieldMarkup $f */
            $f = $this->wire('modules')->get('InputfieldMarkup');
            $f->attr('name', '_sitesync_token_toggle');
            $f->value = '<script>'
                . '(function(){'
                . 'function $$(sel){return document.querySelector(sel);}'
                . 'function run(){'
                . 'var t=$$(\'input[name="github_token"]\'),'
                . 'cb=$$(\'.Inputfield_use_gitsync_token\');'
                . 'if(!t||!cb)return;'
                . 'function upd(){cb.style.display=t.value.length>0?"none":"";}'
                . 't.addEventListener("input",upd);'
                . 'upd();'
                . '}'
                . 'if(document.readyState==="loading")'
                . 'document.addEventListener("DOMContentLoaded",run);'
                . 'else run();'
                . '})();'
                . '</script>';
            $f->skipLabel = Inputfield::skipLabelBlank;
            // The field carries only a <script> tag and exists purely for
            // script DOM presence. Hiding the wrapper keeps the form layout
            // clean (no empty grid slot under the checkbox) – scripts run
            // regardless of CSS visibility.
            $f->wrapAttr('style', 'display:none');
            $fs->add($f);
        }

        /** @var InputfieldURL $f */
        $f = $this->wire('modules')->get('InputfieldURL');
        $f->attr('name', 'repo_url');
        $f->label = $this->_('Repository URL');
        $f->description = $this->_('GitHub repository that holds the contents of /site/.');
        $f->notes = $this->_('Format: https://github.com/owner/repo — one PW installation maps to one repository.');
        $f->attr('placeholder', 'https://github.com/owner/repo');
        $f->columnWidth = 100;
        $fs->add($f);

        $inputfields->add($fs);

        // ---------------------------------------------------------------
        // Fieldset: Webhook
        // ---------------------------------------------------------------
        /** @var InputfieldFieldset $fs */
        $fs = $this->wire('modules')->get('InputfieldFieldset');
        $fs->label = $this->_('Webhook');
        $fs->icon = 'bolt';
        $fs->collapsed = Inputfield::collapsedYes;

        /** @var InputfieldText $f */
        $f = $this->wire('modules')->get('InputfieldText');
        $f->attr('name', 'webhook_secret');
        $f->label = $this->_('Webhook Secret');
        $f->description = $this->_('HMAC secret used to verify incoming webhook payloads. Auto-generated on install. Use the same value as the "Secret" in the GitHub webhook settings.');
        $f->notes = $this->_('Re-generate via: openssl rand -hex 32');
        $f->columnWidth = 70;
        $fs->add($f);

        /** @var InputfieldCheckbox $f */
        $f = $this->wire('modules')->get('InputfieldCheckbox');
        $f->attr('name', 'auto_deploy_on_push');
        $f->label = $this->_('Auto-deploy on push');
        $f->label2 = $this->_('Deploy automatically when a push to the active branch arrives.');
        $f->description = $this->_('If unchecked, every deploy is a manual switch in the admin.');
        $f->columnWidth = 30;
        $fs->add($f);

        // Webhook URL (always shown – static)
        $fullUrl = rtrim($this->wire('config')->urls->httpRoot, '/') . '/sitesync-webhook/';

        /** @var InputfieldMarkup $f */
        $f = $this->wire('modules')->get('InputfieldMarkup');
        $f->label = $this->_('Webhook URL');
        $f->description = $this->_('Add this URL as a webhook in your GitHub repository settings (Settings → Webhooks → Add webhook).');
        $f->value = '<code style="font-size:14px;padding:8px 12px;background:#f5f5f5;border:1px solid #ddd;display:inline-block;border-radius:3px">'
            . $this->wire('sanitizer')->entities($fullUrl)
            . '</code>'
            . '<br><br><small>' . $this->_('Content type: application/json — Events: Just the push event') . '</small>';
        $f->columnWidth = 100;
        $fs->add($f);

        $inputfields->add($fs);

        // ---------------------------------------------------------------
        // Fieldset: Branch Protection
        // ---------------------------------------------------------------
        /** @var InputfieldFieldset $fs */
        $fs = $this->wire('modules')->get('InputfieldFieldset');
        $fs->label = $this->_('Branch Protection');
        $fs->icon = 'shield';
        $fs->collapsed = Inputfield::collapsedYes;

        /** @var InputfieldTextarea $f */
        $f = $this->wire('modules')->get('InputfieldTextarea');
        $f->attr('name', 'protected_branches');
        $f->label = $this->_('Protected branches');
        $f->description = $this->_('Switching to one of these branches requires an extra confirmation. One branch name per line.');
        $f->notes = $this->_('GitHub branch protection (no direct push, PR + review required) on these branches is a hard prerequisite. SiteSync trusts that.');
        $f->rows = 4;
        $f->columnWidth = 100;
        $fs->add($f);

        $inputfields->add($fs);

        // ---------------------------------------------------------------
        // Fieldset: Path Filters
        // ---------------------------------------------------------------
        /** @var InputfieldFieldset $fs */
        $fs = $this->wire('modules')->get('InputfieldFieldset');
        $fs->label = $this->_('Path Filters');
        $fs->icon = 'filter';
        $fs->collapsed = Inputfield::collapsedYes;

        /** @var InputfieldTextarea $f */
        $f = $this->wire('modules')->get('InputfieldTextarea');
        $f->attr('name', 'path_allowlist');
        $f->label = $this->_('Allowlist');
        $f->description = $this->_('Glob patterns relative to /site/. Only files matching at least one pattern will be synced. One pattern per line.');
        $f->notes = $this->_('Examples: templates/** — modules/** — *.php');
        $f->rows = 8;
        $f->columnWidth = 50;
        $fs->add($f);

        /** @var InputfieldTextarea $f */
        $f = $this->wire('modules')->get('InputfieldTextarea');
        $f->attr('name', 'path_denylist');
        $f->label = $this->_('Denylist');
        $f->description = $this->_('Always excluded — even if matched by the allowlist. One pattern per line.');
        $f->notes = $this->_('Critical: assets/, config.php, sessions/ etc. should never be overwritten.');
        $f->rows = 8;
        $f->columnWidth = 50;
        $fs->add($f);

        $inputfields->add($fs);

        // ---------------------------------------------------------------
        // Fieldset: Hooks & Snapshots
        // ---------------------------------------------------------------
        /** @var InputfieldFieldset $fs */
        $fs = $this->wire('modules')->get('InputfieldFieldset');
        $fs->label = $this->_('Hooks & Snapshots');
        $fs->icon = 'cogs';
        $fs->collapsed = Inputfield::collapsedYes;

        /** @var InputfieldText $f */
        $f = $this->wire('modules')->get('InputfieldText');
        $f->attr('name', 'pre_deploy_hook');
        $f->label = $this->_('Pre-deploy hook');
        $f->description = $this->_('Optional PHP file (relative to /site/) executed before each deploy.');
        $f->attr('placeholder', 'templates/_sitesync/pre-deploy.php');
        $f->columnWidth = 50;
        $fs->add($f);

        /** @var InputfieldText $f */
        $f = $this->wire('modules')->get('InputfieldText');
        $f->attr('name', 'post_deploy_hook');
        $f->label = $this->_('Post-deploy hook');
        $f->description = $this->_('Optional PHP file (relative to /site/) executed after each deploy. Typical use: run RockMigrations.');
        $f->attr('placeholder', 'templates/_sitesync/post-deploy.php');
        $f->columnWidth = 50;
        $fs->add($f);

        /** @var InputfieldCheckbox $f */
        $f = $this->wire('modules')->get('InputfieldCheckbox');
        $f->attr('name', 'enable_snapshots');
        $f->label = $this->_('Enable snapshots');
        $f->label2 = $this->_('Create a tar.gz of /site/templates, /site/modules, /site/classes before each switch.');
        $f->columnWidth = 50;
        $fs->add($f);

        /** @var InputfieldInteger $f */
        $f = $this->wire('modules')->get('InputfieldInteger');
        $f->attr('name', 'snapshot_retention');
        $f->label = $this->_('Snapshot retention');
        $f->description = $this->_('Number of recent snapshots to keep.');
        $f->inputType = 'number';
        $f->attr('min', 1);
        $f->attr('max', 100);
        $f->columnWidth = 50;
        $fs->add($f);

        $inputfields->add($fs);

        // Hidden state fields (managed by the module, not the user)
        foreach (['active_branch', 'last_commit_sha', 'last_synced', 'switch_history', 'webhook_held_back', 'last_refresh_error'] as $name) {
            /** @var InputfieldHidden $f */
            $f = $this->wire('modules')->get('InputfieldHidden');
            $f->attr('name', $name);
            $inputfields->add($f);
        }

        /** @var InputfieldHidden $f */
        $f = $this->wire('modules')->get('InputfieldHidden');
        $f->attr('name', 'webhook_active');
        $inputfields->add($f);

        return $inputfields;
    }
}
