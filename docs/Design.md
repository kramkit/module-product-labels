# Design library and brand colors

Under **Copy and design**, open **Design library and brand colors**. Select one of twelve presets to update the base style, colors, scale, border, radius and inset. Placement, copy, targeting and surface overrides stay unchanged. **Undo design** reverses up to twenty recent library applications during the current edit.

Check the short copy at 148 px and the full copy at 276 px. The narrow card falls back to the full copy. Shorten the message or reduce scale if the preview overflows or takes more than two lines. The editor flags contrast below 4.5 to 1. The samples use the entered text. Check [the actual pages](Storefront.md#check-draft-fit) for resolved values and theme-specific styling.

## Store palette

Choose an authorized store view and one of six slots. Enter a pair name and select **Save current colors as new version**. This stores the foreground and background independently of the campaign. Editing requires campaign edit permission for the store. If another operator has saved a newer pair, select **Reload palette** and compare the changes before saving again.

Select one of the ten most recent versions and choose **Use saved pair** to copy those colors into the draft. Changing the palette leaves existing campaigns unchanged. To reuse an older version as the latest one, apply it and save it as a new version. **Undo design** affects the current edit only.

## Reuse a campaign design

Use a campaign’s saved draft as the source for a design plan. Give each target campaign ID explicitly. The plan copies base style, background color, foreground color, position, scale, border, radius and inset. It preserves each target’s copy, media, surface overrides, audience, schedule, and product targeting.

```sh
bin/magento kramkit:labels design-plan --campaign=8 --target=17 --target=22 > design-plan.json
```

The command validates a schema 1 transfer document for up to 25 distinct targets. It reads saved drafts and writes the document to standard output. The source cannot be a target, and withdrawn campaigns cannot participate. Without a valid source and valid targets the command returns an error.

Review the JSON and use the normal transfer dry run to check the proposed drafts. Generate a fresh plan if any target was edited after the export. The file carries full target drafts, and applying it would replace those drafts with the captured values. Apply through the regular import workflow, then review and publish each intended campaign. Keep the plan in a private directory.

```sh
bin/magento kramkit:labels import --file=design-plan.json
```
