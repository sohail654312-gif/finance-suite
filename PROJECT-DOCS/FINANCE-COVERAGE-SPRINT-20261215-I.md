# Finance Suite coverage sprint: SMS transport isolation

- Demo mode exits before resolving a route or constructing a delivery request.
- The SMS channel accepts an optional PSR transport, allowing tests to inspect the actual provider request without transmitting it. The default non-demo transport is unchanged.
- Tests verify that the recipient workspace's configured sender and credentials are selected, and no transport call occurs for absent settings, phone, capability or live mode. All names, account keys, phone numbers and HTTP responses in this verification are synthetic. No message was sent.
