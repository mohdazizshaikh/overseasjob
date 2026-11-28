# Local Mass Completion integration checkpoint (NOT A RELEASE)

Recovered immutable GitHub main artifact: b0d815211b23a79fe18efd0e2155dc361e120d1d, run 45351942527, preview artifact 14901655351, original application manifest 0.9.37. All six existing CI jobs were independently read as successful. The repository's v1.4.1 source-of-truth ledger is preserved, NOT declared migrated. Project v1.5 pack is included as an exact private target reference. The separate 0.31.0 LocalState application remains unavailable; this branch is an integration candidate on recovered GitHub code, never a replacement for uninspected newer work.

## Code changes
- MC26: T01 exact decimal/rational intermediates, annual and first-year results, destination label, explicitly directed optional presentation FX, validated on-device export/reset/print.
- MC27: T02 exact decimal/rational intermediates, required hourly inputs, explicit conditional vs noncash outputs, incomplete FX status and direction, on-device export/reset/print.
- MC28: T05 actual calendar, selected local shift-start weekdays, explicit overnight toggle, minute-precision UTC scanning with quarter-hour suggestions, offsets and end times, on-device export/reset/print.
- MC41: T04 exact decimal/rational intermediates; explicit single private saved budget, confirmation before replacing form and deleting saved budget; key included in existing privacy deletion mechanism.

Technical decisions: 12 decimal-place input precision, exact rational intermediate arithmetic converted to numeric outputs at presentation boundary; 1900–2100 supported selected calendar years, suggested slots on UTC quarter-hour grid, working day means shift start day, Mon–Fri default editable, no inferred holidays. Single saved relocation scenario (no automatic save). Browser-based print/download/storage acceptance must be checked independently. Scope stays frozen.

Other module requirements remain open, particularly unified 23-table database parity, canonical employer publication consent actors/audit, source rights and sampling, actual hosting and backup/restore. Keep all live flags OFF, no automated cutover. No paid services or GitHub writes. Do not mark MC tasks accepted for 0.31.0 from this branch, nor count tests as development tasks. See companion workspace evidence for actual test exit codes.
