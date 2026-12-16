<?php
/**
 * Extend the HestiaCP Pluginable object with our NodeBB object for
 * allocating NodeBB instances.
 *
 * @author Virtuosoft/Stephen J. Carnam
 * @license AGPL-3.0, for other licensing options contact support@virtuosoft.com
 * @link https://github.com/virtuosoft-dev/hcpp-nodebb
 *
 */

if ( ! class_exists( 'NodeBB') ) {
    class NodeBB extends HCPP_Hooks {
        // NodeBB v4 requires NodeJS >= 22 (see install/package.json engines)
        public $supported = ['22', '24'];

        /**
         * Find the latest NodeBB release version (without the "v" prefix).
         * Falls back to git ls-remote when the unauthenticated GitHub API is rate limited.
         */
        private function latest_release_version() {
            global $hcpp;
            $tag = trim( (string) $hcpp->find_latest_repo_tag( 'https://github.com/NodeBB/NodeBB' ) );
            if ( preg_match( '/^v?(\d+\.\d+\.\d+)$/', $tag, $matches ) ) {
                return $matches[1];
            }
            $out = [];
            exec( "git ls-remote --tags https://github.com/NodeBB/NodeBB.git 'refs/tags/v*' 2>/dev/null", $out );
            $best = '';
            foreach ( $out as $line ) {
                if ( preg_match( '#refs/tags/v(\d+\.\d+\.\d+)$#', trim( $line ), $matches ) ) {
                    if ( $best == '' || version_compare( $matches[1], $best, '>' ) ) $best = $matches[1];
                }
            }
            return $best;
        }

        /**
         * Find the newest installed NodeJS version directory for a major, e.g. "v24.24.0".
         */
        private function find_installed_node_version( $major ) {
            $nodes = glob( "/opt/nvm/versions/node/v$major.*", GLOB_ONLYDIR );
            if ( empty( $nodes ) ) return '';
            usort( $nodes, 'version_compare' );
            return basename( end( $nodes ) );
        }

        /**
         * The default NodeJS major: prefer v24, otherwise the newest installed supported major.
         */
        private function default_nodejs_major() {
            foreach ( array_reverse( $this->supported ) as $major ) {
                if ( $this->find_installed_node_version( $major ) != '' ) return $major;
            }
            return '';
        }

        /**
         * Parse the Hestia PostgreSQL credentials (pgsql.conf is space separated key='value').
         */
        private function pgsql_config() {
            $file = '/usr/local/hestia/conf/pgsql.conf';
            if ( ! file_exists( $file ) ) return null;
            $raw = file_get_contents( $file );
            $conf = [];
            $keys = [ 'HOST' => 'host', 'PORT' => 'port', 'USER' => 'user', 'PASSWORD' => 'password', 'TPL' => 'tpl' ];
            foreach ( $keys as $key => $name ) {
                if ( preg_match( "/\\b" . $key . "='([^']*)'/", $raw, $m ) ) {
                    $conf[$name] = stripslashes( $m[1] );
                }
            }
            if ( empty( $conf['host'] ) ) $conf['host'] = 'localhost';
            if ( empty( $conf['port'] ) ) $conf['port'] = '5432';
            if ( empty( $conf['user'] ) ) $conf['user'] = 'postgres';
            if ( empty( $conf['tpl'] ) ) $conf['tpl'] = 'template1';
            return $conf;
        }

        /**
         * Run a psql statement against the Hestia template database. Returns [rc, output].
         */
        private function psql_exec( $conf, $sql ) {
            $cmd = 'PGPASSWORD=' . escapeshellarg( (string) ( $conf['password'] ?? '' ) )
                 . ' psql -h ' . escapeshellarg( $conf['host'] )
                 . ' -U ' . escapeshellarg( $conf['user'] )
                 . ' -p ' . escapeshellarg( (string) $conf['port'] )
                 . ' -d ' . escapeshellarg( $conf['tpl'] )
                 . ' -v ON_ERROR_STOP=1 -Atc ' . escapeshellarg( $sql ) . ' 2>&1';
            $out = []; $rc = 0;
            exec( $cmd, $out, $rc );
            return [ $rc, implode( "\n", $out ) ];
        }

        /**
         * Run a shell command as another user (used for the nodebb system user).
         */
        private function run_as_user( $user, $cmd ) {
            $full = 'su -s /bin/bash ' . escapeshellarg( $user ) . ' -c ' . escapeshellarg( $cmd ) . ' 2>&1';
            $out = []; $rc = 0;
            exec( $full, $out, $rc );
            return [ $rc, implode( "\n", $out ) ];
        }

        /**
         * Read an allocated nodeapp port from the domain ports file.
         */
        private function get_nodeapp_port( $user, $domain, $name = 'nodebb_port' ) {
            $file = "/usr/local/hestia/data/hcpp/ports/$user/$domain.ports";
            if ( ! file_exists( $file ) ) return 0;
            foreach ( explode( "\n", file_get_contents( $file ) ) as $line ) {
                if ( preg_match( '/set\s+\$' . preg_quote( $name, '/' ) . '\s+(\d+)/', $line, $m ) ) {
                    return (int) $m[1];
                }
            }
            return 0;
        }

        /**
         * Customize NodeBB install screen.
         */
        public function hcpp_add_webapp_xpath( $xpath ) {
            if ( ! ( isset( $_GET['app'] ) && $_GET['app'] == 'NodeBB' ) ) return $xpath;
            if ( ! isset( $_SESSION['user'] ) ) return $xpath;
            global $hcpp;

            // Check for bash shell user
            $user = $_SESSION['user'];
            if ( isset( $_SESSION['look'] ) && $_SESSION['look'] != '' ) {
                $user = $_SESSION['look'];
            }
            $user = preg_replace( '/[^a-zA-Z0-9._-]/', '', $user );
            $domain = isset( $_GET['domain'] ) ? $_GET['domain'] : '';
            $domain = preg_replace( '/[^a-zA-Z0-9\.\-]/', '', $domain );

            $shell = '';
            $user_info = $hcpp->run( 'v-list-user ' . escapeshellarg( $user ) . ' json' );
            if ( is_array( $user_info ) && isset( $user_info[$user]['SHELL'] ) ) {
                $shell = $user_info[$user]['SHELL'];
            }

            $notice = '';
            if ( $shell != 'bash' ) {
                $style = '<style>div.u-mb10, button[form="main-form"]{display:none;}</style>';
                $notice = '<div class="u-mb10">Cannot continue. User "' . htmlspecialchars( $user, ENT_QUOTES ) . '" must have bash login ability.</div>';
            } else {
                $style = '<style>#webapp_php_version, label[for="webapp_php_version"]{display:none;}</style>';
                $notice = '<div class="u-mb10">
                              The NodeBB instance lives inside the "nodeapp" folder (next to "public_html"). It can be a
                              standalone instance in the domain root, or in a subfolder using the <b>Install Directory</b>
                              field above. NodeBB requires PostgreSQL; the database is created automatically.
                          </div>';

                // Remove Hestia's public_html related data loss alert if present; NodeBB lives in nodeapp
                $alert_divs = $xpath->query( '//div[@role="alert"][.//p[contains(., "Data Loss Warning")]]' );
                foreach ( iterator_to_array( $alert_divs ) as $alert_div ) {
                    $alert_div->parentNode->removeChild( $alert_div );
                }

                // Insert our own alert about non-empty nodeapp folder
                $folder = "/home/$user/web/$domain/nodeapp";
                if ( is_dir( $folder ) && iterator_count( new \FilesystemIterator( $folder, \FilesystemIterator::SKIP_DOTS ) ) > 0 ) {
                    $notice .= '<div class="alert alert-info u-mb10" role="alert">
                            <i class="fas fa-info"></i>
                            <div>
                                <p class="u-mb10">Data Loss Warning!</p>
                                <p class="u-mb10">Your nodeapp folder already has files uploaded to it. The installer will overwrite your files and/or the installation might fail.</p>
                                <p>Please make sure ~/web/' . $domain . '/nodeapp is empty or an empty subdirectory is specified!</p>
                            </div>
                        </div>';
                }

                // NodeBB always uses PostgreSQL: the host is forced server-side, and the database is required
                $host_select = $xpath->query( '//select[@id="webapp_database_host"]/ancestor::div[contains(@class, "u-mb10")][1]' );
                foreach ( iterator_to_array( $host_select ) as $row ) {
                    $row->setAttribute( 'style', 'display: none;' );
                }
                $create_row = $xpath->query( '//input[@id="webapp_database_create"]/ancestor::div[contains(@class, "form-check")][1]' );
                foreach ( iterator_to_array( $create_row ) as $row ) {
                    $row->setAttribute( 'style', 'display: none;' );
                }
            }
            $xpath = $hcpp->insert_html( $xpath, '/html/head', $style );
            $this->insert_after_heading( $xpath, $notice );
            return $xpath;
        }

        /**
         * Insert notice HTML right after the page heading (or at the top of the form).
         */
        private function insert_after_heading( $xpath, $html ) {
            global $hcpp;
            $headings = $xpath->query( '//div[contains(@class, "form-container")]/h1' );
            if ( $headings->length == 0 ) {
                return $hcpp->insert_html( $xpath, '//div[contains(@class, "form-container")]', $html, true );
            }
            $temp = new DOMDocument();
            libxml_use_internal_errors( true );
            $temp->loadHTML( '<?xml encoding="utf-8" ?><div>' . $html . '</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD );
            libxml_clear_errors();

            $anchor = $headings->item( 0 );
            $parent = $anchor->parentNode;
            foreach ( $temp->documentElement->childNodes as $child ) {
                $parent->insertBefore( $xpath->document->importNode( $child, true ), $anchor->nextSibling );
            }
            return $xpath;
        }

        /**
         * Setup NodeBB with the given options This can be invoked from
         * the command line v-invoke-plugin and is used by the webapp installer.
         */
        public function hcpp_invoke_plugin( $args ) {
            if ( ! is_array( $args ) || count( $args ) < 1 ) return $args;
            global $hcpp;

            // Install NodeBB runtime on a supported NodeJS version
            if ( $args[0] == 'nodebb_install' ) {
                $latest = $this->latest_release_version();
                if ( $latest == '' ) {
                    echo "ERROR: Unable to determine the latest NodeBB release tag.\n";
                    return $args;
                }

                // Detect the currently staged version from the package metadata
                $installed = '';
                foreach ( [ '/opt/nodebb/package.json', '/opt/nodebb/install/package.json' ] as $pkg ) {
                    if ( is_file( $pkg ) ) {
                        $json = json_decode( file_get_contents( $pkg ), true );
                        if ( is_array( $json ) && ! empty( $json['version'] ) ) {
                            $installed = ltrim( trim( $json['version'] ), 'v' );
                            break;
                        }
                    }
                }
                $hcpp->log( "NodeBB runtime: installed v$installed vs latest v$latest" );
                if ( $installed == $latest && is_dir( '/opt/nodebb/node_modules' ) && is_file( '/opt/nodebb/config.json' ) ) {
                    return $args;
                }

                // Wipe old version
                $hcpp->log( shell_exec( 'rm -rf /opt/nodebb 2>&1' ) );

                // Create nodebb user if it doesn't exist
                exec( 'id -u nodebb >/dev/null 2>&1', $out, $rc );
                if ( $rc !== 0 ) {
                    $hcpp->log( shell_exec( 'useradd --system --create-home --shell /usr/sbin/nologin nodebb 2>&1' ) );
                }

                $node_major = $this->default_nodejs_major();
                $node_version = $node_major == '' ? '' : $this->find_installed_node_version( $node_major );
                if ( $node_version == '' ) {
                    echo "ERROR: A supported NodeJS version (v22 or v24) is not installed.\n";
                    return $args;
                }
                $node_bin = '/opt/nvm/versions/node/' . $node_version . '/bin';

                // Clone the NodeBB source and install its dependencies (NodeBB v4 keeps
                // the package manifest in install/package.json and copies it into place)
                $inner = 'export PATH=' . escapeshellarg( $node_bin ) . ':$PATH'
                       . ' && cd /opt/nodebb'
                       . ' && git clone --depth 1 -b ' . escapeshellarg( 'v' . $latest ) . ' https://github.com/NodeBB/NodeBB.git ./'
                       . ' && cp install/package.json package.json'
                       . ' && npm install --omit=dev --no-audit --no-fund';
                $hcpp->log( shell_exec( 'mkdir -p /opt/nodebb && chown nodebb:nodebb /opt/nodebb 2>&1' ) );
                list( $rc, $out ) = $this->run_as_user( 'nodebb', $inner );
                $hcpp->log( $out );
                if ( $rc !== 0 || ! is_file( '/opt/nodebb/install/package.json' ) ) {
                    $hcpp->log( shell_exec( 'rm -rf /opt/nodebb 2>&1' ) );
                    echo "ERROR: Failed to download or install NodeBB v$latest.\n";
                    return $args;
                }

                // Load PostgreSQL credentials from pgsql.conf
                $conf = $this->pgsql_config();
                if ( $conf === null ) {
                    $hcpp->log( shell_exec( 'rm -rf /opt/nodebb 2>&1' ) );
                    echo "ERROR: PostgreSQL is not configured in Hestia (/usr/local/hestia/conf/pgsql.conf not found).\n";
                    return $args;
                }

                // Create a temporary role and database to pre-build NodeBB
                $suffix = bin2hex( random_bytes( 4 ) );
                $tempUser = 'nbb_tmp_' . $suffix;
                $tempDb = $tempUser;
                $tempPassword = bin2hex( random_bytes( 12 ) );

                list( $rc, $out ) = $this->psql_exec( $conf, 'CREATE ROLE "' . $tempUser . '" LOGIN PASSWORD \'' . $tempPassword . '\'' );
                if ( $rc !== 0 ) {
                    $hcpp->log( $out );
                    $hcpp->log( shell_exec( 'rm -rf /opt/nodebb 2>&1' ) );
                    echo "ERROR: Failed to create temporary PostgreSQL role for NodeBB.\n";
                    return $args;
                }
                list( $rc, $out ) = $this->psql_exec( $conf, 'CREATE DATABASE "' . $tempDb . '" OWNER "' . $tempUser . '"' );
                if ( $rc !== 0 ) {
                    $hcpp->log( $out );
                    $this->psql_exec( $conf, 'DROP ROLE IF EXISTS "' . $tempUser . '"' );
                    $hcpp->log( shell_exec( 'rm -rf /opt/nodebb 2>&1' ) );
                    echo "ERROR: Failed to create temporary PostgreSQL database for NodeBB.\n";
                    return $args;
                }

                // Setup the temporary NodeBB so packages and build assets are ready to copy
                $envs = [
                    'NODEBB_URL' => 'http://localhost',
                    'NODEBB_PORT' => '4567',
                    'NODEBB_ADMIN_USERNAME' => 'temp_nodebb',
                    'NODEBB_ADMIN_PASSWORD' => $tempPassword,
                    'NODEBB_ADMIN_EMAIL' => 'nodebb@example.com',
                    'NODEBB_DB' => 'postgres',
                    'NODEBB_DB_HOST' => $conf['host'],
                    'NODEBB_DB_PORT' => (string) $conf['port'],
                    'NODEBB_DB_USER' => $tempUser,
                    'NODEBB_DB_NAME' => $tempDb,
                    'NODEBB_DB_PASSWORD' => $tempPassword,
                    'NODEBB_DB_SSL' => 'false',
                ];
                $inner = 'export PATH=' . escapeshellarg( $node_bin ) . ':$PATH && cd /opt/nodebb && ';
                foreach ( $envs as $key => $value ) {
                    $inner .= 'export ' . $key . '=' . escapeshellarg( $value ) . ' && ';
                }
                $inner .= './nodebb setup';
                list( $rc, $out ) = $this->run_as_user( 'nodebb', $inner );
                $hcpp->log( $out );

                // Always remove the temporary database
                list( $drop_rc, $drop_out ) = $this->psql_exec( $conf, 'DROP DATABASE IF EXISTS "' . $tempDb . '" WITH (FORCE)' );
                if ( $drop_rc !== 0 ) {
                    $this->psql_exec( $conf, 'DROP DATABASE IF EXISTS "' . $tempDb . '"' );
                }
                $this->psql_exec( $conf, 'DROP ROLE IF EXISTS "' . $tempUser . '"' );

                if ( $rc !== 0 || ! is_file( '/opt/nodebb/config.json' ) ) {
                    $hcpp->log( shell_exec( 'rm -rf /opt/nodebb 2>&1' ) );
                    echo "ERROR: NodeBB v$latest setup failed.\n";
                    return $args;
                }
                echo "OK: NodeBB runtime v$latest installed at /opt/nodebb with NodeJS $node_version\n";
            }

            // Uninstall NodeBB
            if ( $args[0] == 'nodebb_uninstall' ) {
                $wipe = 'rm -rf /opt/nodebb';
                $hcpp->log( $wipe );
                $hcpp->log( shell_exec( $wipe ) );
            }

            // Setup NodeBB with the supported NodeJS on the given domain
            if ( $args[0] == 'nodebb_setup' ) {
                try {
                    $options = json_decode( isset( $args[1] ) ? $args[1] : '', true );
                    if ( ! is_array( $options ) ) throw new Exception( 'Invalid setup options.' );
                    $hcpp->log( $options );

                    $user = preg_replace( '/[^a-zA-Z0-9._-]/', '', isset( $options['user'] ) ? $options['user'] : '' );
                    $domain = preg_replace( '/[^a-zA-Z0-9.-]/', '', isset( $options['domain'] ) ? $options['domain'] : '' );
                    if ( $user == '' || $domain == '' || ! is_dir( "/home/$user/web/$domain" ) ) {
                        throw new Exception( 'Unknown user or domain.' );
                    }

                    // NodeBB is started through nodeapp, which requires a bash login shell
                    $user_info = $hcpp->run( 'v-list-user ' . escapeshellarg( $user ) . ' json' );
                    if ( ! is_array( $user_info ) || ! isset( $user_info[$user]['SHELL'] ) || $user_info[$user]['SHELL'] != 'bash' ) {
                        throw new Exception( 'User "' . $user . '" must have bash login ability.' );
                    }

                    // NodeJS major, accepting "24", "v24" or labels such as "v24: ..."
                    $nodejs_version = trim( isset( $options['nodeJS_version'] ) ? (string) $options['nodeJS_version'] : '' );
                    if ( preg_match( '/^v?(\d+)/', $nodejs_version, $matches ) ) $nodejs_version = $matches[1];
                    if ( ! in_array( $nodejs_version, $this->supported, true ) ) {
                        throw new Exception( 'Unsupported NodeJS version: ' . $nodejs_version );
                    }
                    $node_version = $this->find_installed_node_version( $nodejs_version );
                    if ( $node_version == '' ) {
                        throw new Exception( "NodeJS v$nodejs_version is not installed." );
                    }
                    $node_bin = '/opt/nvm/versions/node/' . $node_version . '/bin';

                    // Install directory, relative to the nodeapp folder, without path traversal
                    $subfolder = trim( isset( $options['nodebb_folder'] ) ? (string) $options['nodebb_folder'] : '', " \t\n\r\0\x0B/" );
                    if ( $subfolder != '' && ( ! preg_match( '#^[a-zA-Z0-9._/-]+$#', $subfolder ) || preg_match( '#(^|/)\.{1,2}(/|$)#', $subfolder ) ) ) {
                        throw new Exception( 'Invalid install directory.' );
                    }
                    $nodeapp_folder = "/home/$user/web/$domain/nodeapp";
                    $nodebb_folder = $subfolder == '' ? $nodeapp_folder : $nodeapp_folder . '/' . $subfolder;

                    // Administrator account
                    $admin_user = trim( isset( $options['nodeBB_username'] ) ? (string) $options['nodeBB_username'] : '' );
                    $admin_email = trim( isset( $options['nodeBB_email'] ) ? (string) $options['nodeBB_email'] : '' );
                    $admin_pass = isset( $options['nodeBB_password'] ) ? (string) $options['nodeBB_password'] : '';
                    if ( $admin_user == '' || $admin_email == '' || $admin_pass == '' ) {
                        throw new Exception( 'NodeBB administrator username, email, and password are required.' );
                    }

                    // Database credentials (created by Hestia as PostgreSQL)
                    $db_name = trim( isset( $options['database_name'] ) ? (string) $options['database_name'] : '' );
                    $db_user = trim( isset( $options['database_user'] ) ? (string) $options['database_user'] : '' );
                    $db_pass = isset( $options['database_password'] ) ? (string) $options['database_password'] : '';
                    if ( $db_name == '' || $db_user == '' || $db_pass == '' ) {
                        throw new Exception( 'NodeBB requires a PostgreSQL database.' );
                    }
                    $conf = $this->pgsql_config();
                    if ( $conf === null ) {
                        throw new Exception( 'PostgreSQL is not configured in Hestia.' );
                    }

                    // The pre-built NodeBB runtime must exist (v-invoke-plugin nodebb_install)
                    if ( ! is_file( '/opt/nodebb/install/package.json' ) || ! is_dir( '/opt/nodebb/node_modules' ) ) {
                        throw new Exception( 'NodeBB runtime is not installed yet; run v-invoke-plugin nodebb_install.' );
                    }

                    // Create parent nodeapp folder first this way to avoid CLI permissions issues
                    if ( ! is_dir( $nodeapp_folder ) ) {
                        mkdir( $nodeapp_folder, 0755, true );
                        chown( $nodeapp_folder, $user );
                        chgrp( $nodeapp_folder, $user );
                    }
                    $hcpp->runuser( $user, 'mkdir -p ' . escapeshellarg( $nodebb_folder ) );

                    // Stop any NodeBB daemon started by a previous installation in this folder
                    if ( is_file( $nodebb_folder . '/config.json' ) ) {
                        $hcpp->runuser( $user, 'export PATH=' . escapeshellarg( $node_bin ) . ':$PATH && cd ' . escapeshellarg( $nodebb_folder ) . ' && ./nodebb stop >/dev/null 2>&1' );
                    }

                    // Copy over initial nodeapp files
                    $hcpp->copy_folder( __DIR__ . '/nodeapp', $nodebb_folder, $user );
                    chmod( $nodeapp_folder, 0755 );

                    // Pin the exact NodeJS version for nodeapp
                    file_put_contents( $nodebb_folder . '/.nvmrc', $node_version );

                    // Stop and delete any stale PM2 app for this domain, then allocate the port
                    $hcpp->runuser( $user, 'pm2 delete ' . escapeshellarg( "nodebb | $domain" ) . ' > /dev/null 2>&1; pm2 save --force > /dev/null 2>&1' );
                    $hcpp->nodeapp->shutdown_apps( $nodeapp_folder );
                    $hcpp->nodeapp->allocate_ports( $nodeapp_folder );
                    $port = $this->get_nodeapp_port( $user, $domain, 'nodebb_port' );
                    if ( $port == 0 ) throw new Exception( 'Unable to allocate a NodeBB port.' );

                    // Build the URL, accounting for SSL and subfolder
                    $ssl = false;
                    $ssl_dir = "/home/$user/conf/web/$domain/ssl";
                    if ( is_dir( $ssl_dir ) && iterator_count( new \FilesystemIterator( $ssl_dir, \FilesystemIterator::SKIP_DOTS ) ) > 0 ) {
                        $ssl = true;
                    }
                    $url = ( $ssl ? 'https://' : 'http://' ) . $domain . ( $subfolder == '' ? '' : '/' . $subfolder );

                    // Fill out config.json
                    $nodebb_secret = bin2hex( random_bytes( 16 ) );
                    $config = file_get_contents( $nodebb_folder . '/config.json' );
                    $config = str_replace( '%nodebb_secret%', $nodebb_secret, $config );
                    $config = str_replace( '%database_host%', str_replace( "'", "\\'", $conf['host'] ), $config );
                    $config = str_replace( '%database_port%', (string) $conf['port'], $config );
                    $config = str_replace( '%database_name%', str_replace( "'", "\\'", $db_name ), $config );
                    $config = str_replace( '%database_user%', str_replace( "'", "\\'", $db_user ), $config );
                    $config = str_replace( '%database_password%', str_replace( "'", "\\'", $db_pass ), $config );
                    $config = str_replace( '%nodebb_port%', (string) $port, $config );
                    $config = str_replace( '%nodebb_url%', $url, $config );

                    // Copy over pre-installed NodeBB runtime files
                    $hcpp->copy_folder( '/opt/nodebb', $nodebb_folder, $user );

                    // Overwrite the config.json file and hand ownership back to the user
                    file_put_contents( $nodebb_folder . '/config.json', $config );
                    chown( $nodebb_folder . '/config.json', $user );
                    chgrp( $nodebb_folder . '/config.json', $user );
                    chmod( $nodebb_folder . '/config.json', 0640 );

                    // Invoke the setup script to install NodeBB
                    $setup_envs = [
                        'NODEBB_URL' => $url,
                        'NODEBB_PORT' => (string) $port,
                        'NODEBB_ADMIN_USERNAME' => $admin_user,
                        'NODEBB_ADMIN_PASSWORD' => $admin_pass,
                        'NODEBB_ADMIN_EMAIL' => $admin_email,
                        'NODEBB_DB' => 'postgres',
                        'NODEBB_DB_HOST' => $conf['host'],
                        'NODEBB_DB_PORT' => (string) $conf['port'],
                        'NODEBB_DB_USER' => $db_user,
                        'NODEBB_DB_NAME' => $db_name,
                        'NODEBB_DB_PASSWORD' => $db_pass,
                        'NODEBB_DB_SSL' => 'false',
                    ];
                    $cmd = 'export PATH=' . escapeshellarg( $node_bin ) . ':$PATH && cd ' . escapeshellarg( $nodebb_folder ) . ' && ';
                    foreach ( $setup_envs as $key => $value ) {
                        $cmd .= 'export ' . $key . '=' . escapeshellarg( $value ) . ' && ';
                    }
                    $cmd .= './nodebb setup';
                    $hcpp->log( $hcpp->runuser( $user, $cmd ) );

                    // Update proxy and restart nginx
                    if ( $nodeapp_folder == $nodebb_folder ) {
                        $domain_info = $hcpp->run( 'v-list-web-domain ' . escapeshellarg( $user ) . ' ' . escapeshellarg( $domain ) . ' json' );
                        $ext = isset( $domain_info[$domain]['PROXY_EXT'] ) ? $domain_info[$domain]['PROXY_EXT'] : '';
                        $ext = str_replace( ' ', ',', $ext );
                        $hcpp->run( 'v-change-web-domain-proxy-tpl ' . escapeshellarg( $user ) . ' ' . escapeshellarg( $domain ) . " 'NodeApp' " . escapeshellarg( $ext ) . " 'no'" );
                    } else {
                        $hcpp->nodeapp->generate_nginx_files( $nodeapp_folder );
                        $hcpp->nodeapp->startup_apps( $nodeapp_folder );
                    }
                    $hcpp->run( 'v-restart-proxy' );
                    echo 'OK: NodeBB installed at ' . $nodebb_folder . ' using NodeJS ' . $node_version;
                } catch ( \Throwable $e ) {
                    echo 'ERROR: ' . $e->getMessage();
                }
            }
            return $args;
        }

        /**
         * Intercept form submission to flag database creation
         */
        public function hcpp_ob_started( $args = null ) {
            if ( isset( $_REQUEST['app'] ) && $_REQUEST['app'] == 'NodeBB' && isset( $_REQUEST['webapp_database_create'] ) ) {
                if ( session_status() == PHP_SESSION_NONE ) {
                    session_start();
                }
                $dbuser = isset( $_SESSION['user'] ) ? $_SESSION['user'] : '';
                if ( isset( $_SESSION['look'] ) && trim( $_SESSION['look'] ) != "" ) $dbuser = $_SESSION['look'];
                $dbuser = preg_replace( '/[^a-zA-Z0-9._-]/', '', $dbuser );
                if ( $dbuser != '' ) {
                    touch( '/tmp/nodebb_pgsql_' . $dbuser );
                }
            }
            return $args;
        }

        /**
         * Intercept database creation to specify pgsql, utf8 instead of mysql, utf8mb4
         */
        public function v_add_database( $args ) {
            if ( ! isset( $args[0] ) ) return $args;
            $user = preg_replace( '/[^a-zA-Z0-9._-]/', '', $args[0] );
            if ( $user == '' ) return $args;
            $marker = '/tmp/nodebb_pgsql_' . $user;
            if ( file_exists( $marker ) ) {
                if ( filemtime( $marker ) > ( time() - 30 ) ) {
                    $args[4] = 'pgsql';
                    $args[6] = 'utf8';
                    // Use the configured PostgreSQL host instead of the MySQL host from the form
                    $conf = $this->pgsql_config();
                    if ( $conf !== null && ! empty( $conf['host'] ) ) {
                        $args[5] = $conf['host'];
                    }
                }
                unlink( $marker );
            }
            return $args;
        }

        /**
         * Whether the given conf folder serves a NodeBB app
         */
        private function is_nodebb_domain( $folder ) {
            $file = $folder . '/nginx.conf_nodeapp';
            if ( ! file_exists( $file ) ) return false;
            $content = file_get_contents( $file );
            return strpos( $content, ':$nodebb_port;' ) !== false;
        }

        /**
         * Stop and delete the NodeBB PM2 app when its domain is deleted.
         * (nodeapp's shutdown_apps still parses the old "app-domain" naming, so
         * apps named "nodebb | domain" would otherwise be left behind.)
         */
        public function v_delete_web_domain( $args ) {
            global $hcpp;
            if ( ! isset( $args[0] ) || ! isset( $args[1] ) ) return $args;
            $user = preg_replace( '/[^a-zA-Z0-9._-]/', '', $args[0] );
            $domain = preg_replace( '/[^a-zA-Z0-9.-]/', '', $args[1] );
            if ( $user == '' || $domain == '' ) return $args;
            if ( ! is_dir( "/home/$user/web/$domain/nodeapp" ) ) return $args;
            if ( ! $this->is_nodebb_domain( "/home/$user/conf/web/$domain" ) ) return $args;
            $cmd = "pm2 delete 'nodebb | $domain' > /dev/null 2>&1; pm2 save --force > /dev/null 2>&1";
            $hcpp->runuser( $user, $cmd );
            return $args;
        }

        /**
         * Check daily for NodeBB updates and install them.
         */
        public function nodeapp_autoupdate() {
            global $hcpp;
            $latest = $this->latest_release_version();
            if ( $latest == '' ) return null;

            // Collect NodeBB apps that are behind the latest release
            $candidates = [];
            $all = $hcpp->run( 'v-list-users json' );
            if ( ! is_array( $all ) ) return null;
            foreach ( $all as $user => $details ) {
                if ( ! isset( $details['SHELL'] ) || $details['SHELL'] != 'bash' ) continue;
                $raw = $hcpp->runuser( $user, 'pm2 jlist' );
                $list = json_decode( '[' . $hcpp->delLeftMost( $raw, '[' ), true );
                if ( ! is_array( $list ) ) continue;
                foreach ( $list as $p ) {
                    if ( ! isset( $p['name'] ) || strpos( $p['name'], 'nodebb | ' ) !== 0 ) continue;
                    $path = isset( $p['pm2_env']['pm_cwd'] ) ? $p['pm2_env']['pm_cwd'] : ( isset( $p['pm2_env']['cwd'] ) ? $p['pm2_env']['cwd'] : '' );
                    if ( $path == '' || strpos( $path, '/nodeapp' ) === false ) continue;
                    $pkg = json_decode( (string) @file_get_contents( $path . '/install/package.json' ), true );
                    $current = is_array( $pkg ) && ! empty( $pkg['version'] ) ? ltrim( $pkg['version'], 'v' ) : '';
                    if ( $current == $latest ) continue;
                    $candidates[] = [ 'user' => $user, 'path' => $path, 'from' => $current ];
                }
            }

            if ( count( $candidates ) > 0 ) {
                $hcpp->nodeapp->do_maintenance( function( $stopped ) use ( $hcpp, $candidates, $latest ) {
                    foreach ( $candidates as $candidate ) {
                        $path = $candidate['path'];
                        $user = $candidate['user'];
                        $version = trim( (string) @file_get_contents( $path . '/.nvmrc' ) );
                        $node_bin = '/opt/nvm/versions/node/' . $version . '/bin';
                        if ( $version == '' || ! is_dir( $node_bin ) ) {
                            $major = $this->default_nodejs_major();
                            $version = $major == '' ? '' : $this->find_installed_node_version( $major );
                            $node_bin = '/opt/nvm/versions/node/' . $version . '/bin';
                        }
                        if ( $version == '' || ! is_dir( $node_bin ) ) continue;
                        $cmd = 'export PATH=' . escapeshellarg( $node_bin ) . ':$PATH'
                             . ' && cd ' . escapeshellarg( $path )
                             . ' && git fetch --depth 1 origin tag ' . escapeshellarg( 'v' . $latest )
                             . ' && git reset --hard ' . escapeshellarg( 'v' . $latest )
                             . ' && ./nodebb upgrade';
                        $hcpp->log( "Updating NodeBB in $path from v{$candidate['from']} to v$latest" );
                        $hcpp->log( $hcpp->runuser( $user, $cmd ) );
                    }
                }, $this->supported, [ 'nodebb' ] );
            }

            // Refresh the shared pre-built NodeBB runtime
            $hcpp->run( 'v-invoke-plugin nodebb_install' );
            return null;
        }
    }
    global $hcpp;
    $hcpp->register_plugin( NodeBB::class );
}
