## Description

Please include a concise summary of the changes and the related issue (if applicable).

Fixes # (issue number)

## Type of Change

- [ ] Bug fix (non-breaking change which fixes an issue)
- [ ] New feature (non-breaking change which adds functionality)
- [ ] Breaking change (fix or feature that would cause existing functionality to not work as expected)
- [ ] Documentation update

## Checklist

- [ ] My code follows the project's coding standards (PER-CS, `composer cs-check`)
- [ ] I have performed a self-review of my code
- [ ] I have added tests that prove my fix is effective or that my feature works
- [ ] New and existing unit/integration tests pass locally with my changes
- [ ] I have updated the documentation accordingly
- [ ] I have updated `docs/CHANGELOG.md` if applicable
- [ ] I have updated `specs/001-baseline/spec.md` if behaviour, ports or configuration changed
- [ ] No document content, field value, file name or secret in new logs, exceptions, events or audit entries

## Testing

Please describe the tests you ran to verify your changes:

```bash
composer test
composer cs-check
composer phpstan
make test-with-db   # when database behaviour changed
```

## Screenshots (if applicable)

Add screenshots to help explain your changes.

## Additional Notes

Add any other notes about the PR here.
