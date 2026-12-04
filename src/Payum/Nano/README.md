<h2 align="center">Supporting Payum</h2>

Payum is an MIT-licensed open source project with its ongoing development made possible entirely by the support of community and our customers. If you'd like to join them, please consider:

- [Become a sponsor](https://github.com/sponsors/payum)

---

# Nano

The Payum extension to take payments in [Nano](https://nano.org) (XNO). The customer sends XNO straight to the
merchant's account: there is no card, no sign-up and no fee, and a transfer settles in about a second.

```php
<?php

use Payum\Core\PayumBuilder;
use Payum\Nano\NanoConfig;

$payum = (new PayumBuilder())
    ->addDefaultStorages()
    ->registerGateway('nano', new NanoConfig(
        account: 'nano_3t6k35gi95xu6tergt6p69ck76ogmitsa8mnijtpxm9fkcm736xtoncuohr3',
        rpcUrl: 'https://your-node.example/rpc', // optional
    ))
    ->getPayum()
;
```

`account` must be a valid `nano_` (or `xrb_`) address; its checksum is verified.

## Amounts

A payment's currency must be `XNO`, and its total amount is read in micro-XNO: one minor unit is 10^-6 XNO, so
1.5 XNO is a total amount of `1500000`. The gateway converts it to raw (1 XNO = 10^30 raw) with string arithmetic,
so nothing is lost to floating point, and refuses amounts above 2^128 - 1 raw.

## Capture and confirmation

Capturing a payment stores `amount_raw` and a `nano_uri` (`nano:<account>?amount=<raw>`) in its details, for the
customer's wallet or a QR code, and leaves the payment pending.

With an `rpcUrl`, capture and sync ask the node for a receivable block of at least that amount sent to the account,
and mark the payment captured, with the block hash as its transaction id, once there is one. The node is only read
from; the gateway holds no keys and never sends funds. Without an `rpcUrl` the payment stays pending until your
application confirms it.

Every payment goes to the same account, so a receivable block cannot tell two payments of the same amount apart.
Give each payment a distinct amount, or confirm payments yourself, when that matters.

## Resources

* [Site](https://payum.dev/)
* [Nano RPC protocol](https://docs.nano.org/commands/rpc-protocol/)
* [Issue Tracker](https://github.com/Payum/Payum/issues)

## License

Nano is released under the [MIT License](LICENSE).
