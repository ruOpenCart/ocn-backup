# OCN Backup

## Short description

Back up store files and the database locally from the admin panel or command line.

## Description

OCN Backup captures your store files and database. Before an upgrade, take a snapshot and verify that you can restore it to a separate test store. Use the admin panel for manual backups or the command line for automation.

Requires Linux and the PHP mysqli extension. In version 1.3.0, support for Yandex Disk, Google Drive and Dropbox is experimental and was tested with simulated APIs. Scheduled uploads and automatic deletion of older cloud copies are off by default.

**Compatibility**

Extension version 1.3.0. Minimum and tested OpenCart version is 4.1.0.4. Requires PHP 8.1 or later.

**Before installation**

Restoring a snapshot can overwrite files and database records, including orders placed since the snapshot. Keep a separate copy off the server. Make an independent backup of the files and database. Test the extension on a test store first. Before changing a live store, confirm that you have completed these checks and understand the consequences.

You use this software at your own risk. The author accepts no liability whatsoever.

[Documentation in Russian](https://opencart.name/projects/ocn/backup/) · [GitHub](https://github.com/ruOpenCart/ocn-backup) · [Release 1.3.0](https://github.com/ruOpenCart/ocn-backup/releases/tag/v1.3.0)
