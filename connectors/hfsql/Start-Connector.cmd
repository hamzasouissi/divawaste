@echo off
rem Opens the connector's window (double-click).
start "" powershell.exe -NoProfile -ExecutionPolicy Bypass -STA -WindowStyle Hidden -File "%~dp0DivaWasteConnector-UI.ps1"
