# Bundle external operation safety

Bundle member rows carry a small operation journal: `pending_operation`,
`operation_started_at`, `operation_attempts`, and `operation_error`. The claim is
written before a panel mutation and cleared only after the result is persisted.
It protects against a process crash between the remote side effect and the
local database write; it is not a remote idempotency key or a complete audit
ledger.

An ambiguous mutation must leave the Bundle in `manual_review`. This includes
connection loss after sending the request, HTTP 408, redirects, and HTTP 5xx.
Do not retry the mutation or refund its payment automatically: the panel may
already have applied it. A definite rejection (ordinary 4xx) or a failure
proven to occur before the mutation was sent may release the claim for a later
attempt. Read-only GET failures may be retried by the normal sync cadence.

For 3x-ui, a login connection failure is pre-send because the account API
request has not started. A malformed mutation response without the API's
`success` flag is ambiguous. A traffic-read failure other than a confirmed
missing traffic row must fail the usage snapshot; treating it as zero could
raise pooled limits from incorrect usage data.

The scheduled `syncDue` pass moves member claims older than two minutes (or
claims missing their start timestamp) to `manual_review`. This is a safety
threshold, not a lease that authorizes another worker to take over the same
mutation.

Bundle deletion must retain its local records whenever a member's remote key
is unknown and the member is not already confirmed `gone`. In particular, a
create that may have succeeded before its remote key was saved must be
reconciled by an operator before the Bundle can be deleted. Deleting the local
row would lose the only reference needed to locate and remove a possible
orphan account.

If the first member of a new Bundle is definitely rejected, with no remote
member created, the empty local Bundle is discarded and the definite rejection
is returned to payment provisioning so its normal retry/refund policy can run.
Likewise, a first-member renewal rejection releases its claim. Once an earlier
member has been renewed, a later failure is partial and the Bundle is frozen.

Operator reconciliation should inspect each panel and member, record the
confirmed remote state, and only then resolve `manual_review`. The current
schema has no separate append-only operation table, remote idempotency token,
or automatic reconciliation protocol; the member fields preserve the pending
operation and its latest error for that manual process.
