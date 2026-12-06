# PS Batch for OpenCart

[Русский](README.ru.md)

Select products by category, manufacturer, stock, price or missing catalog data. Preview each proposed change, apply it to the selected products and use the journal to undo it. PS Batch edits base prices, group prices, discounts, specials, option adjustments, descriptions, SEO URLs, images and product relationships. Import prices from CSV or XLSX by product identifier.

## Install

1. Back up the database and store files. Choose the package for your OpenCart version.
2. On OpenCart 3, open **Extensions → Installer** and upload the OC3 ZIP. If your installer restricts destination directories, copy the contents of the archive’s `upload/` directory into the OpenCart root, keeping the directory structure.
3. On OpenCart 4.0.2.3, upload **ps_batch.ocmod.zip** under **Extensions → Installer**, then click **Install** next to PS Batch in the installer list. Keep the filename when uploading.
4. Open **Extensions → Extensions → Modules**, install **PS Batch** and open its settings. Check the table and event counts. Open **Catalog → PS Batch**.
5. The interface follows the selected admin language. To select Russian, first enable a Russian admin language pack in the store.

## Update

Back up the files and database. On OC3 replace the module files with those from the new archive. Open the module settings to apply schema updates and check the version, table count and event count. On OC4 back up the existing extension directory, then replace its files with the matching package contents in `extension/ps_batch/` and open the settings. Keep the installed module and its journal when updating. Preview a small selection and check that previous journal entries are available.

If the server disables PHP OPcache timestamp checks, reload PHP after replacing the files, then confirm the new version on the settings page.

## First operation

Select a category or tick individual products, choose **Product price**, enter an adjustment and open the preview. Check the product count, the before and after values, and the skipped items. Apply the operation, then open its journal entry. Undo restores matching items and reports conflicts if another edit has changed their values.

Use a preset to save a frequently used selection and action. Import a file to match supplier prices by SKU or model. XLSX requires the PHP ZipArchive and XMLReader extensions. The settings page controls rounding defaults and journal retention (30 days by default). Old product URLs can issue a 301 redirect if SEO URLs and rewriting are enabled.

## Permissions and support

Grant the staff group access to the PS Batch module. Applying and undoing changes also require modify permission for the module and for `catalog/product`. Review the site details in **Settings → Support** before sending a support request.

[Release history](CHANGELOG.md) · [MIT license](LICENSE) · [Studio support](https://studiops.ru/modules/)
