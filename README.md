# hcpp-nodebb
A plugin for Hestia Control Panel (via hestiacp-pluginable) that enables hosting a NodeBB instance.
With this plugin installed, a new Quick Installer option will appear. User accounts can host their own NodeBB instance either in the root domain or as a subfolder installation. For instance, it is possible to run WordPress in the root domain while having NodeBB installed on the same domain in a subfolder (i.e. https://example.com/nodebb-forum).

## Requirements
- Hestia Control Panel 1.10.x or newer with [HestiaCP-Pluginable](https://github.com/virtuosoft-dev/hestiacp-pluginable) (pluginable 2.x) and [HCPP-NodeApp](https://github.com/virtuosoft-dev/hcpp-nodeapp) installed.
- NodeApp must have NodeJS **v22** or **v24** installed (NodeBB v4 requires NodeJS 22 or newer). The installer defaults to **v24** and lists only the NodeJS majors actually installed.
- Hestia's PostgreSQL support (`DB_SYSTEM` includes `pgsql`). NodeBB databases are created as PostgreSQL with the `utf8` charset automatically.

## Installation
Clone the latest release version (i.e. replace **v2.0.0** below with the latest release version) to the nodebb folder:

```
cd /usr/local/hestia/plugins
sudo git clone --branch v2.0.0 https://github.com/virtuosoft-dev/hcpp-nodebb nodebb
```

Note: It is important that the destination plugin folder name is `nodebb`.

Be sure to logout and login again to your Hestia Control Panel as the admin user or, as admin, visit Server (gear icon) -> Configure -> Plugins -> Save; the plugin will immediately start installing dependencies in the background (this downloads the latest NodeBB release, installs its packages and pre-builds it once into `/opt/nodebb`).

A notification will appear under the admin user account indicating *"NodeBB plugin has finished installing"* when complete. This may take awhile before the options appear in Hestia. You can force manual installation via:

```
cd /usr/local/hestia/plugins/nodebb
sudo ./install
sudo touch "/usr/local/hestia/data/hcpp/installed/nodebb"
```

## Support the creator
You can help this author's open source development endeavors by donating any amount to Stephen J. Carnam @ Virtuosoft. Your donation, no matter how large or small helps pay for essential time and resources to create MIT and GPL licensed projects that you and the world can benefit from. Click the link below to donate today :)
<div>
         

[<kbd> <br> Donate to this Project <br> </kbd>][KBD]


</div>


<!---------------------------------------------------------------------------->

[KBD]: https://virtuosoft.com/donate

https://virtuosoft.com/donate
