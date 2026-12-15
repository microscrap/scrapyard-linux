---
type: Concept
title: I2C
description: One i2c-dev fd per bus shared by every slave, every transfer an I2C_RDWR through ext-chardev, transactions, the kernel-driver check, probing as i2cdetect does.
tags: [i2c, i2c-dev, rdwr, offload]
status: draft
generated: { by: claude-opus-5-5/claude-code, at: "2026-12-02T02:58:43Z" }
sources:
  - id: driver
    resource: src/I2C/PosixI2CConnectionDriver.php
    title: PosixI2CConnectionDriver
  - id: factory
    resource: src/I2C/PosixI2CConnectionFactory.php
    title: PosixI2CConnectionFactory
  - id: transport
    resource: src/I2C/PosixI2CTransport.php
    title: PosixI2CTransport
  - id: max
    resource: src/I2C/Enums/I2CRdwrIoctlMaxMsgs.php
    title: I2CRdwrIoctlMaxMsgs
---

# Connection

`connectTo(N)` → `posix_open("/dev/i2c-N", O_RDWR|O_CLOEXEC)`. The int fd is the registered handle; every `device(N, addr)` transport shares it. `disconnect()` → `posix_close`. A transport's `close()` releases nothing — the fd belongs to the bus.

# Calls

Every call: `ensureOpen()`, `ensureFits()` (framework's 8192-byte message limit), `awaitTurn()` (waits for this slave's earlier `via()` jobs). Every transfer is `Chardev\I2C_RDWR` on a `Chardev\I2cMessages`; messages carry the address, so the fd's current slave never matters.

| Call | Wire |
|---|---|
| `probe()` | `i2cdetect`'s rule: SMBus quick write; a one-byte SMBus read at 0x30-0x37 and 0x50-0x5F, or when the adapter has no quick write |
| `read()` / `write()` | one message |
| `writeRead()` | write message + read message, repeated START |
| `writeFrom($spans)` / `writeLeadFrom($lead, $spans)` | one write message; a lone span is sent from its address, anything else is gathered with `I2cMessages::copy()` |
| `bulkWrite()` | a message per chunk; batches of 42 (`I2C_RDWR_IOCTL_MAX_MSGS`), STOP between batches |
| `transact()` | the framework's `I2CMessages::of()` cuts it; one `I2C_RDWR` per group, lines and waits between |

Refused → `false` / -1 / `TransactionOutcome::refused(position of the group)`.

# Kernel drivers

`I2C_RDWR` does not look at who else uses an address; `I2C_SLAVE` does (EBUSY). `unclaimed()` asks `I2C_SLAVE` until it says yes once. Checked by `read`, `write`, `writeFrom`, `writeLeadFrom`, `probe` and `transact`; not by `writeRead` and `bulkWrite`, which never did.

# What a transaction cannot say here

Refused before anything is sent: over 42 messages in one group (`tooManyMessages`), and one read message going to more than one place (`readScattered`): `read()` beside `readInto()`, or `readInto()`s that do not continue each other.

# via()

Base framework behaviour: a `BusGig` naming `PosixI2CConnectionDriver` runs on a worker pool. A pool worker builds its own driver and opens its own `/dev/i2c-N` (close-on-exec keeps the parent's fd out). The kernel serialises transfers per adapter across processes.
