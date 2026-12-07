//go:build !windows

package main

func openDevice() (deviceSession, error) { return nil, unsupported }
func localProbe() string                 { return "windows_required" }
