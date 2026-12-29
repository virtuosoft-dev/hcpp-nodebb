<?php

declare(strict_types=1);

namespace Hestia\WebApp\Installers\NodeBB;

use Hestia\WebApp\BaseSetup;
use Hestia\WebApp\InstallationTarget\InstallationTarget;
use RuntimeException;

class NodeBBSetup extends BaseSetup {
    private const SUPPORTED_NODE_MAJORS = ['22', '24'];

    private const NODE_LABELS = [
        '22' => 'v22 - Jod (LTS)',
        '24' => 'v24 - Krypton (LTS)',
    ];

    protected array $info = [
        "name" => "NodeBB",
        "group" => "forum",
        "version" => "latest",
        "thumbnail" => "nodebb-thumb.png",
    ];

    protected array $config = [
        "form" => [
            "nodebb_folder" => [
                "type" => "text",
                "value" => "/",
                "placeholder" => "/",
                "label" => "Install Directory",
            ],
            "nodeBB_username" => [
                "type" => "text",
                "value" => "nbbadmin",
                "label" => "NodeBB Admin Username",
            ],
            "nodeBB_email" => [
                "type" => "text",
                "value" => "",
                "label" => "NodeBB Admin Email",
            ],
            "nodeBB_password" => [
                "type" => "password",
                "value" => "",
                "label" => "NodeBB Admin Password",
            ],
            "nodeJS_version" => [
                "type" => "select",
                "value" => "v24",
                "label" => "NodeJS Version",
                "options" => [
                    "v22" => self::NODE_LABELS['22'],
                    "v24" => self::NODE_LABELS['24'],
                ],
            ],
        ],
        "database" => true,
        "resources" => [],
        "server" => [
            "nginx" => [],
            "php" => [
                "supported" => ["8.1", "8.2", "8.3", "8.4", "8.5"],
            ],
        ],
    ];

    /**
     * Offer only the NodeJS majors that are actually installed for NodeApp.
     */
    public function getConfig(string $section = ''): mixed {
        $config = parent::getConfig($section);

        if ($section !== '' && $section !== 'form') {
            return $config;
        }

        $form = $section === '' ? $config['form'] : $config;
        $installed = [];
        foreach (glob('/opt/nvm/versions/node/v*', GLOB_ONLYDIR) ?: [] as $dir) {
            $version = ltrim(basename($dir), 'v');
            $major = strtok($version, '.');
            if ($major !== false && in_array($major, self::SUPPORTED_NODE_MAJORS, true)) {
                // Non-numeric option keys: Hestia's form template uses the key as the
                // option value and compares it against "value" to pick the default.
                $installed["v$major"] = self::NODE_LABELS[$major] ?? "v$major";
            }
        }

        if (!empty($installed)) {
            ksort($installed, SORT_STRING);
            $form['nodeJS_version']['options'] = $installed;
            if (!isset($installed[(string) $form['nodeJS_version']['value']])) {
                $form['nodeJS_version']['value'] = (string) array_key_last($installed);
            }
        }

        if ($section === '') {
            $config['form'] = $form;
            return $config;
        }
        return $form;
    }

    /**
     * Mark the pending database creation as PostgreSQL before the database is
     * created. The panel form sets this marker from hcpp_ob_started(), but
     * CLI callers such as the Quick start wizard never see that hook.
     */
    public function install(InstallationTarget $target, array $options): void {
        $user = preg_replace('/[^a-zA-Z0-9._-]/', '', (string) $this->appcontext->user());
        if ($user !== '') {
            @touch('/tmp/nodebb_pgsql_' . $user);
        }
        try {
            parent::install($target, $options);
        } finally {
            // Clear the marker if the install bailed before creating the database
            if ($user !== '' && is_file('/tmp/nodebb_pgsql_' . $user)) {
                @unlink('/tmp/nodebb_pgsql_' . $user);
            }
        }
    }

    protected function setupApplication(InstallationTarget $target, array $options): void {
        global $hcpp;

        $username = trim((string) ($options['nodeBB_username'] ?? ''));
        $email = trim((string) ($options['nodeBB_email'] ?? ''));
        $password = (string) ($options['nodeBB_password'] ?? '');
        if ($username === '') {
            throw new RuntimeException('NodeBB administrator username is required.');
        }
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new RuntimeException('A valid NodeBB administrator email is required.');
        }
        if ($password === '') {
            throw new RuntimeException('NodeBB administrator password is required.');
        }

        $database = $target->database;
        if (!$database->createDatabase || $database->name === '' || $database->user === '') {
            throw new RuntimeException('NodeBB requires a PostgreSQL database; leave database creation enabled.');
        }

        $options['user'] = $this->appcontext->user();
        $options['domain'] = $target->domain->domainName;
        // Use the exact database names Hestia created (already prefixed and lowercased)
        $options['database_name'] = $database->name;
        $options['database_user'] = $database->user;
        $options['database_password'] = $database->password;

        $result = trim(
            (string) $hcpp->run(
                'v-invoke-plugin nodebb_setup ' . escapeshellarg(json_encode($options)),
            ),
        );
        if (preg_match('/^ERROR:\s*(.*)$/m', $result, $matches)) {
            throw new RuntimeException($matches[1]);
        }
        if (strpos($result, 'OK:') === false) {
            throw new RuntimeException('NodeBB setup failed: ' . $result);
        }
    }
}
