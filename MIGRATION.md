# Import merchant SKU assignments

Use a local CSV export you are authorized to use. Create or import the destination campaigns in Product Labels first, then export them to find their external keys. The migration command updates SKU assignments in those existing drafts. Store views, audiences, categories, copy, schedules and live revisions keep their values.

Map the headings in the merchant file to the campaign key, SKU and operation. Headings and campaign keys are case sensitive. Supported operations are `assign`, `exclude` and `remove`. Assign and exclude each move the SKU out of the opposing list. Remove clears it from both lists. Use one row for each campaign and SKU pair.

```csv
Promotion,Item code,Action
winter-kits,PACK-BLUE,assign
winter-kits,PACK-GREY,exclude
winter-kits,PACK-GREEN,remove
```

```sh
bin/magento kramkit:labels:migrate /path/merchant-labels.csv \
  --key-column=Promotion --sku-column='Item code' --operation-column=Action \
  > mapped-labels.json
```

For a file containing only assignments, use `--assign-all` in place of `--operation-column`. If the headings are already `external_key`, `sku` and `operation`, use the defaults.

The command validates the merged JSON through the normal Product Labels import dry run. Review the document in **Marketing → Product Labels → Import/Export** before applying it as a draft batch. If a destination draft changes during migration, regenerate the JSON against the updated draft before import. Review and publish campaign revisions through their regular workflow.

Use comma-separated UTF-8 with one record per line. Quoted fields can contain commas and doubled quotes. The file can be up to 2 MB and contain up to 10,000 assignment rows. Only the selected columns participate in conversion. Duplicate mappings, invalid assignments and missing campaign keys stop the conversion and identify the CSV line where possible.
