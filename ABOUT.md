# About Me

## Why this role

I'm a full-stack engineer with 8+ years of experience, PHP/Laravel as my primary backend stack, and Claude Code and Cursor as part of my daily workflow. I've built SaaS products from scratch, led small teams, and I'm used to working async without needing someone to define the scope for me. The AI-native culture and the fact that the founder reviews every PR are both things I find motivating rather than intimidating.

## How you work with AI tools

I use Claude Code and Cursor daily. I direct them at well-scoped tasks — generating boilerplate, exploring unfamiliar codebases, writing test cases for behaviour I've already specified. I override the model when it drifts toward a simpler-but-wrong solution, when it misses a domain invariant I know from context, or when its output looks plausible but hasn't been tested. I treat AI output as a first draft that still needs my judgment, not as a finished answer.

## Your last project — Livefarm SaaS Platform

- **One ambiguity I faced:** When I joined, the brief was "rebuild the legacy app into a modern SaaS product." Nobody had fully defined what that meant in practice — which parts of the legacy system to keep, which to throw away, and what "modern" actually looked like for the users. I resolved it by talking directly to the people using the old system, reading the old codebase, and making deliberate judgment calls about what was technical debt versus what was actually load-bearing business logic that only looked like technical debt.

- **One tradeoff I made:** I chose to keep the core database schema closer to the legacy structure than I would have liked, rather than doing a full redesign upfront. A clean schema redesign would have taken weeks and blocked everything else. The pragmatic call was to migrate incrementally and accept some awkward data models in the short term. It slowed down certain features later, but kept the product moving for paying customers in the meantime.

- **One mistake I made:** Some of the most-used tables had redundant foreign key columns which, at the time, I thought were unnecessarily violating normal forms. After normalising the database, I realised those columns were there for performance reasons. If I had to do it again, I would map out all the queries made against those tables before making any normalisation decisions.

- **One review comment that changed my mind:** A colleague pointed out that my API responses were not standardised and would break structure in certain edge cases. I had been relying on the framework's internal mechanisms for response formatting. After looking at it more carefully, I agreed it was better to build a custom response formatter for a consistent structure across all endpoints — a small change that made the API significantly more predictable to consume.
