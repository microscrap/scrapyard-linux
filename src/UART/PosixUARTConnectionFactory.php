<?php

namespace Microscrap\ScrapyardLinux\UART;

use GeneralPurposeIO\Contracts\UART\DataBits;
use GeneralPurposeIO\Contracts\UART\FlowControl;
use GeneralPurposeIO\Contracts\UART\Parity;
use GeneralPurposeIO\Contracts\UART\StopBits;
use GeneralPurposeIO\Contracts\UART\UARTException;
use GeneralPurposeIO\UART\UARTConnectionFactory;
use Microscrap\ScrapyardLinux\UART\Enums\TermiosFlag;

class PosixUARTConnectionFactory extends UARTConnectionFactory
{
    public function __construct(
        string $device,
        PosixUARTConnectionDriver $driver
    ) {
        parent::__construct($device, $driver);
    }

    protected function device(): string
    {
        return $this->device;
    }

    /** Opened close-on-exec, so no child process inherits the port, and never as this process's controlling terminal. */
    protected function getHandle(): SerialPort
    {
        $fd = posix_open($this->device, O_RDWR | O_NOCTTY | O_CLOEXEC);

        if ($fd < 0) {
            throw UARTException::couldNotOpenUARTPort($this->device);
        }

        $termios = tcgetattr($fd);

        // the rate goes last, on its own: one with no B* constant (256000) never passes through a termios array
        if ($termios === false
            || tcsetattr($fd, TCSANOW, $this->applyLine($this->raw($termios))) !== 0
            || posi_set_baud_rate($fd, $this->baud_rate) !== 0) {
            posix_close($fd);

            throw UARTException::couldNotConfigureUARTPort($this->device);
        }

        return new SerialPort($fd, $this->device, $this->baud_rate);
    }

    /** $termios with this connection's data bits, parity, stop bits, flow control and never-waiting reads. */
    public function applyLine(array $termios): array
    {
        $termios['c_cflag'] &= ~CS8;
        $termios['c_cflag'] |= match ($this->data_bits) {
            DataBits::FIVE => CS5,
            DataBits::SIX => CS6,
            DataBits::SEVEN => CS7,
            DataBits::EIGHT => CS8,
        };

        if ($this->parity === Parity::NONE) {
            $termios['c_cflag'] &= ~PARENB;
        } else {
            $termios['c_cflag'] |= PARENB;

            if ($this->parity === Parity::ODD) {
                $termios['c_cflag'] |= PARODD;
            } else {
                $termios['c_cflag'] &= ~PARODD;
            }
        }

        if ($this->stop_bits === StopBits::TWO) {
            $termios['c_cflag'] |= CSTOPB;
        } else {
            $termios['c_cflag'] &= ~CSTOPB;
        }

        if ($this->flow_control === FlowControl::HARDWARE) {
            $termios['c_cflag'] |= TermiosFlag::CRTSCTS->value;
        } else {
            $termios['c_cflag'] &= ~TermiosFlag::CRTSCTS->value;
        }

        $xon_xoff = IXON | IXOFF;

        if ($this->flow_control === FlowControl::SOFTWARE) {
            $termios['c_iflag'] |= $xon_xoff;
        } else {
            $termios['c_iflag'] &= ~$xon_xoff;
        }

        // VMIN=0 VTIME=0: a read hands back what the kernel holds, possibly nothing, and never waits. Waiting belongs
        // to ppoll() or the loop, both with the caller's timeout, so a silent device cannot hang a read.
        $termios['c_cc'][VMIN] = 0;
        $termios['c_cc'][VTIME] = 0;

        return $termios;
    }

    /** $termios as cfmakeraw(3) leaves it: bytes pass through unchanged both ways. */
    private function raw(array $termios): array
    {
        $termios['c_iflag'] &= ~(IGNBRK | BRKINT | PARMRK | ISTRIP | INLCR | IGNCR | ICRNL | IXON);
        $termios['c_oflag'] &= ~OPOST;
        $termios['c_lflag'] &= ~(TermiosFlag::ECHO_INPUT->value | ECHONL | ICANON | ISIG | IEXTEN);

        return $termios;
    }
}
