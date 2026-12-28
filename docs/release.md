# Release checklist

- [ ] Confirm the new version follows semantic versioning. Document changes to public APIs, contract and report formats, defaults and exit codes.
- [ ] Review all tracked files, examples and commit author details. Exclude real exports, secrets, local paths, caches and development dependencies.
- [ ] Run Composer validation, dependency audit, core tests and the bounded-memory smoke test in [CONTRIBUTING](../CONTRIBUTING.md).
- [ ] Run the Laravel 12 and 13 matrix, check auto-discovery, real file and streamed responses, and verify the Pest fixture. Check the Boost guidelines and skill in a fresh app.
- [ ] Validate JSON schemas against the bundled fixtures and command output. Verify redaction and exit codes 0, 1 and 2.
- [ ] Update the changelog, confirm the MIT licence and verify links. Inspect the source archive.
- [ ] Confirm a green public CI run on the exact commit. Push an annotated version tag and create the corresponding GitHub release.
- [ ] Verify the correct Packagist maintainer and indexed version. Confirm a clean public Composer installation without a path repository, run the README demo and check the installed source reference.
- [ ] Check the published documentation links and package metadata. Never reuse a released tag.
