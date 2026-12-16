module.exports = {
    apps: (function() {
        const fs = require('fs');

        // Load default PM2 compatible nodeapp configuration.
        let nodeapp = require('/usr/local/hestia/plugins/nodeapp/nodeapp.js')(__filename);
        let domain = nodeapp._domain;
        let user = nodeapp._user;

        // Get url, account for SSL, subfolder
        let root = __dirname.replace(/.*\/nodeapp/, '').trim();
        if (!root.startsWith('/')) root = '/' + root;

        // Check for SSL
        let url = 'http://';
        let sslPath = '/home/' + user + '/conf/web/' + domain + '/ssl';
        if (fs.existsSync(sslPath)) {
            if (fs.readdirSync(sslPath).length !== 0) {
                url = 'https://';
            }
        }
        url += domain + root;

        // Update the config.json file
        let config = JSON.parse(fs.readFileSync(__dirname + '/config.json'));
        config.url = url;
        config.port = String(nodeapp._port);
        // NodeBB runs behind Hestia's nginx reverse proxy. Without trusting the
        // X-Forwarded-Proto header Express never considers HTTPS requests secure,
        // so secure session cookies are withheld and login / socket.io fail.
        if (typeof config.trust_proxy === 'undefined') {
            config.trust_proxy = true;
        }
        fs.writeFileSync(__dirname + '/config.json', JSON.stringify(config, null, 2));

        // Run NodeBB in the foreground under PM2 so stop/restart are managed properly
        // (NodeBB's own "./nodebb start" detaches a daemon that PM2 cannot track)
        if (nodeapp.hasOwnProperty('_debugPort')) {
            nodeapp.script = nodeapp.cwd + '/app.js';
        } else {
            nodeapp.script = nodeapp.cwd + '/loader.js';
            nodeapp.args = '--no-daemon --no-silent';
        }
        nodeapp.kill_timeout = 5000;
        return [nodeapp];
    })()
}
