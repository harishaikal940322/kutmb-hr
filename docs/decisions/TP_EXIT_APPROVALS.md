# Owner approval: Tamat Perkhidmatan, 3 December 2026

Applies to MOD-005 CT-DEC-003/030/031 and related staff service workflows. Owner approved all seven choices and autonomous implementation. These are approved design decisions, not a claim of independent HR/legal sign-off.

| ID | Approved choice | Rule |
|---|---|---|
| TP-AP01 | A | Count the termination month in full. |
| TP-AP02 | A | Round exact termination prorata ties upwards to the nearest half day. Existing non-exit new-hire tie handling is unchanged. |
| TP-AP03 | C | Correct confirmed final reports through an independently confirmed amendment; retain original history. |
| TP-AP04 | C | HR records external payment evidence, independent HR confirms, then post ledger closure; no payroll automation. |
| TP-AP05 | C | Amend official exit date via independent confirmation and leave-impact reconciliation. |
| TP-AP06 | C | Allow retrospective exit with reason, documentary reference, independent HR confirmation and impact review. |
| TP-AP07 | C | Allow draft cancellation; confirmed exit cancellation requires independent confirmation and reconciliation; never delete history. |

Implementation status is separate in CURRENT_HANDOFF. Do not automatically reverse prior ledger transactions or payment evidence; preserve audit and source allocations. Current-year/single-rate supported calculation boundaries remain unless explicitly extended. 

## Implementation checkpoint (3 December 2026)

All approvals are recorded. AP01/02 exit calculation and AP06 retrospective case evidence implemented; AP03 report amendment before settlement; AP05/07 date amendment/cancellation with independent decision, impact guard and history; AP04 external payment evidence and exact-source ledger closure for positive payout without residual deficit. Post-settlement correction/reversal, historical closed-year and complex-rate reconciliation, and previously prepared negative settlements with remaining positive Tabung are not implemented. Owner review/runtime verification pending.
