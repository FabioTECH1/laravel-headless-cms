# Laravel Headless CMS maintenance

## Roles and models

- The primary agent orchestrates maintenance work and decides when independent review is needed.
- Delegate implementation to Sol 6.1 (`gpt-6.1-sol`) with high reasoning effort.
- Delegate planning, auditing, and independent testing to Astra 6 (`gpt-6-astra`) with medium reasoning effort.
- These model preferences remain in effect until the user changes them. If a requested model is unavailable, report that and ask before substituting another model.

## Review and push workflow

- Have Astra plan work that requires a plan, then have Sol implement it.
- The developer runs relevant checks during implementation; Astra independently reviews and tests when an audit is needed.
- Before carrying out a requested push, hold the changes locally until Astra has audited the changes being pushed and material findings have been resolved and verified.
- The orchestrator may initiate an audit earlier, including after implementation, based on the scope and risk of the change.
- Report unresolved findings and verification limits clearly. Do not claim an audit or test passed without evidence.
- These workflow rules do not independently authorize a push or deployment.
