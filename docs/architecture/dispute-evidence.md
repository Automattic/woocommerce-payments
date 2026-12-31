# Dispute evidence system

Non-obvious invariants for the dispute challenge UI in `client/disputes/new-evidence/`: field resolution, matrix keys, `CUSTOMER_COMMUNICATION` auto-merge and repurposing, cover letter ordering, and visibility filtering.

## Product types and `'multiple'` normalization

Behind `_wcpay_feature_dispute_additional_evidence_types` (`isDisputeAdditionalEvidenceTypesEnabled`), the form switches from the legacy 4-option dropdown (including `'multiple'`) to the matrix-driven 6-option dropdown (`physical_product`, `digital_product_or_service`, `offline_service`, `booking_reservation`, `event`, `other`).

The backend can still return `suggested_product_type = 'multiple'` for mixed orders, and saved drafts can store `'multiple'` in `__product_type` metadata. On initial load with the flag on, `index.tsx` normalizes `'multiple'` to `'other'` so the dropdown does not enter an invalid state. The legacy path (flag off) still honors `'multiple'` (including a legacy-only `subscription_canceled x multiple` entry).

## Two-tier field resolution

`getRecommendedDocumentFields()` (`recommended-document-fields.ts`) resolves fields in this order:
1. Feature flag off -> legacy `orderedFields + reasonSpecificFields[reason]` (retained as a rollback escape hatch until the flag is removed).
2. Visa compliance dispute (`reason === 'noncompliant'` or `enhancedEligibilityTypes` includes `'visa_compliance'`) -> short-circuits to a fixed two-field set (`CUSTOMER_COMMUNICATION` "Upload evidence" + `UNCATEGORIZED_FILE` "Other documents").
3. Status-dependent reasons (`duplicate` -> `duplicateStatus`, `credit_not_processed` -> `refundStatus`) use composite keys `${productType}__${status}` in `evidence-matrix.ts`; a status-less lookup returns `undefined`. All other reasons look up `evidenceMatrix[reason][productType]`.
4. Matrix match -> matrix fields plus auto-merged base "Customer communication" (below). No match -> falls back to legacy fields.

Note: `REFUND_RECEIPT_DOCUMENTATION` in `document-field-keys.ts` is an alias for Stripe's `duplicate_charge_documentation`.

## Base field auto-merge and field ordering

On the matrix path, a base **Customer communication** field (`key: customer_communication`, `order: 20`) is auto-merged into every matrix entry **unless** the entry already defines a field with `key === DOCUMENT_FIELD_KEYS.CUSTOMER_COMMUNICATION`.

- Slot fields before or after it using `order` values relative to `20` (for example `10` Receipt, `20` auto-merged Customer communication, `30` Refund policy, `100` Other documents).
- To suppress auto-merge and repurpose that Stripe slot (for example as "Other documents"), include `CUSTOMER_COMMUNICATION` explicitly in the matrix entry with your custom label and `order`.

## Cover letter attachment ordering and field repurposing

In `cover-letter-generator.ts`, `standardAttachments` uses its **array index** as the default sort order. Most bugs in this area happen when a matrix entry places a field in a different UI position than its `standardAttachments` array index.

- Use `orderForReasons` (values relative to other items' array indices; see the index map comment at the top of `standardAttachments`) and `labelForReasons` to align cover letter order and labels with the UI. Both filter on `{ reasons, productTypes?, refundStatuses? }`.
- Duplicate-status labels are **not** in `labelForReasons`; they use the separate top-level `labelForStatus: { status, label }` property.
- Ties in `sortOrder` break stably by array index (so `order: 5` on index 3 sorts after index 4 and before index 5).
- **Repurposing trap:** When reusing one Stripe field for different meanings across combinations (such as `SERVICE_DOCUMENTATION` serving four different purposes), always add **both** `labelForReasons` and `orderForReasons`. Forgetting `orderForReasons` leaves the repurposed field at its original array index.

## Critical state and save behaviors

- **Cover letter regeneration:** Changing `productType` regenerates the cover letter and resets `isCoverLetterManuallyEdited`. Clearing the cover letter counts as a manual edit so it stays empty until the user triggers **Restore generated letter**.
- **Empty `uncategorized_text` must be sent:** `doSave` always sends `uncategorized_text` even when empty; omitting it leaves Stripe holding the previously saved draft text.
- **Evidence visibility filtering:** Document values remain in `evidence` state when switching product types (except shipping docs, cleared for non-shipping types), but cover letter generation zeros out fields not recommended by the active matrix via `getApplicableEvidence()`. Files remain in Stripe, which is the most common cause of "missing evidence" reports.
- **Shipping step (`shipping-utils.ts`):** Shown only when `productType === 'physical_product'` and `reason` is not in `ReasonsNoShipping` (`duplicate`, `subscription_canceled`, `credit_not_processed`).

## Testing gotchas

When adding a new reason x product type combination, update `evidence-matrix-spec-validation.test.ts` (`implementedCombinations`), `cover-letter-generator.test.ts`, and `recommended-document-fields.test.ts`:
- When `CUSTOMER_COMMUNICATION` keeps its default label, add `"Customer communication"` to both `uiFields.shouldInclude` and `coverLetterAttachments.shouldInclude` (easy to miss because it is auto-merged at runtime rather than listed in the matrix).
- `coverLetterAttachments.shouldExclude` must list only labels excluded by `onlyForReasons`, `onlyForProductTypes`, or `excludeWhen`, not fields merely absent from the matrix. The spec-validation test populates all Stripe fields, so unfiltered fields (`RECEIPT`, `REFUND_POLICY`, `SHIPPING_DOCUMENTATION`) always appear; only `CUSTOMER_SIGNATURE` is excluded for non-physical types.
- **Local dev override:** Use **WCPay Dev -> Enable dispute reason override** in WCPay Dev Tools to test any dispute reason against an existing local dispute.
