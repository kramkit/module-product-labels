# Background campaign reviews

An Admin review of an entire website with more than 500 catalog products runs in the background. A review for up to 50 explicit SKUs or a selected variant runs in the request. Both use the campaign evaluator and the same saved-draft checks.

The editor shows queue state, processed catalog products, and the catalog scan start time on a completed report. The product count is an estimate based on website assignments at submission. The final report counts evaluated selections and unique selected variants. When elapsed time reaches five minutes, the editor flags the review as late. Completed reports retain full counts while you page through the results.

Each Admin account has one background review slot. Starting a new comparison replaces the previous job and its report. Changing the draft or preview context in the editor also cancels its pending comparison. A cancellation takes effect at the next batch boundary. Select **Restart review** to submit the current draft and context again.

## Scheduling and retention

Run the standard Magento cron entry. The `kramkit_label_reviews` group runs separately from the default group. To check its schedule on a test installation, run:

```sh
bin/magento cron:run --group kramkit_label_reviews
```

The worker processes one job at a time. An interrupted or unexpectedly failed attempt restarts the scan from the first product, with a maximum of three attempts per job. A pending job expires after 30 minutes. A completed, cancelled or failed job expires after 15 minutes. The worker deletes expired jobs and their associated result rows.

The report is available only to the Admin who requested it and still has access to the campaign and required store views. The publication token is available only for a matching saved campaign revision with visible output. Publishing recalculates the comparison using the current inputs and rejects a stale review.

## Final approval and publication

Each saved version can retain up to four explicit review contexts. Remove an unwanted context and run **Review changes** again before submitting. Each full review expires 15 minutes after its token was issued. Waiting in the queue counts toward that deadline. Allow enough time for the earliest review to remain valid through the end of the scan. Review the new version again after approval.

**Approve** and **Publish** submit an action even on small catalogs. The editor returns immediately after the request is recorded. A queued action leaves the live page and revision alone. Follow products scanned and contexts completed in the final check panel. You can leave the editor and reopen the campaign with the same account. Use **Check status** after an interruption. Use **Cancel final check** before completion to keep the existing publication. If the write already succeeded, check the returned result and pause the live campaign if necessary.

Magento cron runs a separate group every minute. To test the group in isolation, run the command once to generate schedules and again when the next entry is due.

```sh
bin/magento cron:run --group kramkit_label_actions
```

The worker takes one action at a time. It checks current operator access, every saved digest including off-page decisions, competing revisions and approval requirements. Normal product and category saves and deletions, bulk attribute updates, website assignment changes and native product import saves and deletions invalidate running scans conservatively, including unrelated catalog edits. Schedule large imports separately. This is a rolling comparison. It does not freeze inventory, custom imports, price feeds or future offers. Check the storefront against the actual promotion before launch.

| Result | Operator action |
| --- | --- |
| Queued or running | Allow cron to finish. If progress stalls, inspect the group schedule and worker logs. The next worker restarts an interrupted scan from the beginning, up to three attempts. |
| Complete | Choose **Refresh campaign**. Check the version, effective time and store. A completed approval leaves publication to a separate action. |
| Cancelled, expired or stale | Inspect the current draft and catalog, then run fresh comparisons. Retrying the same request retrieves its existing receipt. |
| Denied | Ask an administrator to check the account, role and store views. A revoked operator may lose access to the receipt. |
| Failed | Inspect cron and application logs. Resolve the cause, check the live revision and run a fresh review. |

Only the original operator with current permission can query or cancel the action. One active action is allowed per campaign. An encrypted copy of the review tokens is cleared at the end of processing. Cron removes receipts 24 hours after the earliest token deadline. Preserve the normal campaign history for the audit trail. Pausing a live campaign remains immediate and supersedes pending actions.

## Acceptance checks

1. On a test website with more than 500 products, review a saved eligible campaign. Confirm that progress advances and that page navigation loads the same summary with different product rows.
2. Compare the final report against an independently counted fixture that includes products with multiple variants, suppressed labels, and an unchanged label. Verify the reason counts and the catalog product and unique variant totals.
3. Start a new background comparison and cancel it. Confirm the progress stops, the prior job cannot publish, and Restart review starts a new comparison.
4. Request a report as a different Admin and remove the requesting Admin's access to the preview store during another run. Verify that both attempts to read the report are denied.
5. Interrupt a test worker after its first batch, then restart cron. Verify that the new attempt begins from the first product and produces a single set of rows. Repeat the interruption through the third attempt and verify that the job fails.
6. Change the saved draft, an incumbent campaign, or a price that affects the proposed label after a successful comparison. Verify that publication requires a fresh review.
7. Confirm an explicit SKU review and an entire website at or below 500 products still complete directly. On a representative 100,000-product website, record the background duration and verify the late warning if it exceeds five minutes.
8. Submit a four-context approval or publication. Confirm the receipt appears before the worker starts, leaving history and the live revision unchanged. Reopen the editor, check the progress and cancel the action. Run a fresh review and submit twice. Confirm the same receipt and exactly one committed revision.
9. Revoke publishing rights or enable second-person approval while a check is pending. Confirm the unapproved change stays unpublished. Repeat with a catalog edit during a scan, an expired token and a worker interruption.
