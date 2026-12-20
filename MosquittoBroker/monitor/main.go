package main

import (
	"bufio"
	"bytes"
	"fmt"
	"io"
	"os"
	"os/exec"
)

func main() {
	if len(os.Args) > 1 && os.Args[1] == "serve" {
		serveBroker()
		return
	}

	// Return the broker PID and private port without keeping the PHP process open.
	input, err := io.ReadAll(io.LimitReader(os.Stdin, 512*1024))
	if err != nil {
		return
	}
	executable, err := os.Executable()
	if err != nil {
		return
	}
	monitor := exec.Command(executable, "serve")
	detach(monitor)
	monitor.Stdin = bytes.NewReader(input)
	stdout, err := monitor.StdoutPipe()
	if err != nil || monitor.Start() != nil {
		return
	}
	line, err := bufio.NewReader(stdout).ReadString('\n')
	if err != nil {
		_ = monitor.Process.Kill()
	}
	_ = stdout.Close()
	_ = monitor.Process.Release()
	if err == nil {
		fmt.Print(line)
	}
}
