# Security

TLA-PHP reads code that may come from others, so these are meant to hold:

- `tla php` parses the application and runs it in an interpreter of its own. It does not load it into PHP, and it has no access to the
  network or to a database. It writes no files, and reads none outside of the project but PHP files that the code includes.
- `tla check` never runs programs for a specification: `IOExec` is refused. The modules that read and write files do so, as in TLC.
- `.env` is read for the settings of a scenario. Reports may show values that the code computes, so look at a report before you publish it.

If one of them does not hold, please do not open a public issue. Use "Report a vulnerability" in the Security tab of the repository. The latest
version gets the fixes.

A bug that TLA-PHP finds in somebody else's project belongs to that project: follow its security policy.
