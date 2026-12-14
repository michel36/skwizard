; SK-Wizard Windows installer (NSIS). Built by installer/build.sh.
Unicode true
!include "MUI2.nsh"

!ifndef VERSION
  !define VERSION "1.0.0"
!endif
!define APP "SK-Wizard"
!macro REMOVE_APP_FILES
  !define /redef _D "$INSTDIR"
  RMDir /r "${_D}\bin"
  RMDir /r "${_D}\locales"
  RMDir /r "${_D}\php"
  RMDir /r "${_D}\src"
  RMDir /r "${_D}\templates"
  RMDir /r "${_D}\vendor"
  RMDir /r "${_D}\www"
  RMDir /r "${_D}\webcache"
  Delete "${_D}\SK-Wizard.exe"
  Delete "${_D}\README.txt"
  Delete "${_D}\settings.json"
  Delete "${_D}\skwizard.ico"
  Delete "${_D}\debug.log"
  Delete "${_D}\*.pak"
  Delete "${_D}\*.dll"
  Delete "${_D}\*.bin"
  Delete "${_D}\icudtl.dat"
  Delete "${_D}\vk_swiftshader_icd.json"
!macroend

!define UNINST_KEY "Software\Microsoft\Windows\CurrentVersion\Uninstall\${APP}"

Name "${APP}"
OutFile "${OUTFILE}"
; Per-user install: no admin rights needed, and the app folder stays writable.
RequestExecutionLevel user
InstallDir "$LOCALAPPDATA\Programs\${APP}"
InstallDirRegKey HKCU "Software\${APP}" "InstallDir"
SetCompressor /SOLID lzma
BrandingText "${APP} ${VERSION}"
VIProductVersion "${VERSION}.0"
VIAddVersionKey "ProductName" "${APP}"
VIAddVersionKey "FileDescription" "${APP} Setup"
VIAddVersionKey "FileVersion" "${VERSION}"
VIAddVersionKey "LegalCopyright" "SK-Wizard"

!define MUI_ICON "skwizard.ico"
!define MUI_UNICON "skwizard.ico"
!define MUI_ABORTWARNING
!define MUI_FINISHPAGE_RUN "$INSTDIR\SK-Wizard.exe"
!define MUI_FINISHPAGE_RUN_TEXT "Start SK-Wizard"

!insertmacro MUI_PAGE_WELCOME
!insertmacro MUI_PAGE_DIRECTORY
!insertmacro MUI_PAGE_INSTFILES
!insertmacro MUI_PAGE_FINISH
!insertmacro MUI_UNPAGE_CONFIRM
!insertmacro MUI_UNPAGE_INSTFILES
!insertmacro MUI_LANGUAGE "English"

Section "Install"
  SetOutPath "$INSTDIR"
  ; Close a running copy so files can be replaced on upgrade.
  nsExec::Exec 'taskkill /IM SK-Wizard.exe /F'
  RMDir /r "$INSTDIR\www"
  RMDir /r "$INSTDIR\src"
  RMDir /r "$INSTDIR\vendor"
  File /r "${STAGE}\*.*"
  WriteUninstaller "$INSTDIR\Uninstall.exe"

  CreateDirectory "$SMPROGRAMS\${APP}"
  CreateShortcut "$SMPROGRAMS\${APP}\${APP}.lnk" "$INSTDIR\SK-Wizard.exe" "" "$INSTDIR\skwizard.ico"
  CreateShortcut "$SMPROGRAMS\${APP}\Uninstall ${APP}.lnk" "$INSTDIR\Uninstall.exe"
  CreateShortcut "$DESKTOP\${APP}.lnk" "$INSTDIR\SK-Wizard.exe" "" "$INSTDIR\skwizard.ico"

  WriteRegStr HKCU "Software\${APP}" "InstallDir" "$INSTDIR"
  WriteRegStr HKCU "${UNINST_KEY}" "DisplayName" "${APP}"
  WriteRegStr HKCU "${UNINST_KEY}" "DisplayVersion" "${VERSION}"
  WriteRegStr HKCU "${UNINST_KEY}" "Publisher" "${APP}"
  WriteRegStr HKCU "${UNINST_KEY}" "DisplayIcon" "$INSTDIR\skwizard.ico"
  WriteRegStr HKCU "${UNINST_KEY}" "InstallLocation" "$INSTDIR"
  WriteRegStr HKCU "${UNINST_KEY}" "UninstallString" '"$INSTDIR\Uninstall.exe"'
  WriteRegDWORD HKCU "${UNINST_KEY}" "NoModify" 1
  WriteRegDWORD HKCU "${UNINST_KEY}" "NoRepair" 1
SectionEnd

Section "Uninstall"
  nsExec::Exec 'taskkill /IM SK-Wizard.exe /F'
  ; Remove only what the installer wrote, in case it was installed into a folder with other files.
  !insertmacro REMOVE_APP_FILES
  Delete "$INSTDIR\Uninstall.exe"
  RMDir "$INSTDIR"
  Delete "$DESKTOP\${APP}.lnk"
  RMDir /r "$SMPROGRAMS\${APP}"
  DeleteRegKey HKCU "${UNINST_KEY}"
  DeleteRegKey HKCU "Software\${APP}"
  ; Settings, SMTPs and send history in %APPDATA%\SK-Wizard are kept.
SectionEnd
