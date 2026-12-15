# Finance Suite coverage sprint: installed module cache reliability

The optional installed-module compatibility path now caches a named adapter containing only local registry metadata and enabled state. It no longer attempts to serialize an anonymous wrapper or an installed runtime object with private services. The cache can be rebuilt after ordinary enable/disable/install/uninstall operations. Failing module initialization is contained and logged without expanding the exception message.

The tests use a serializing memory cache and repository-owned synthetic fixtures, not an external module or production deployment. Discovery restrictions and default module settings are unchanged.
