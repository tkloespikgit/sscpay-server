Unicode True
RequestExecutionLevel user
ManifestDPIAware true
CRCCheck force
SetCompressor zlib
AllowSkipFiles off
!include "MUI2.nsh"
!include "x64.nsh"
!include "WinVer.nsh"
!include "WordFunc.nsh"
!define NAME "SSCPay Wallet"
!define KEY "Software\Microsoft\Windows\CurrentVersion\Uninstall\SSCPay Wallet"
!define ROOT "$LOCALAPPDATA\Programs\SSCPay Wallet"
!define MUI_ICON "app\wallet.ico"
!define MUI_UNICON "app\wallet.ico"
Name "$(title)"
BrandingText "SSCPay Wallet"
InstallDir "${ROOT}"
VIProductVersion "${VERSION}.0"
VIAddVersionKey "ProductName" "${NAME}"
VIAddVersionKey "CompanyName" "SSCPay"
VIAddVersionKey "FileDescription" "SSCPay Wallet Setup"
VIAddVersionKey "LegalCopyright" "SSCPay"
VIAddVersionKey "FileVersion" "${VERSION}"
VIAddVersionKey "ProductVersion" "${VERSION}"
!ifdef UNINSTALLER
    ; Extract a standalone uninstaller for Authenticode, without executing any installer.
    OutFile "generator.exe"
    !uninstfinalize 'cp "%1" "Uninstall.exe"' = 0
    !insertmacro MUI_UNPAGE_CONFIRM
    !insertmacro MUI_UNPAGE_INSTFILES
!else
    OutFile "SSCPay-Wallet.exe"
    !insertmacro MUI_PAGE_WELCOME
    !insertmacro MUI_PAGE_INSTFILES
    !insertmacro MUI_PAGE_FINISH
!endif
!insertmacro MUI_LANGUAGE "English"
!insertmacro MUI_LANGUAGE "SimpChinese"
LangString title ${LANG_ENGLISH} "SSCPay Wallet ${VERSION}"
LangString title ${LANG_SIMPCHINESE} "SSCPay Wallet ${VERSION}"
LangString closeFirst ${LANG_ENGLISH} "Close SSCPay Wallet and try again."
LangString closeFirst ${LANG_SIMPCHINESE} "请完全退出 SSCPay Wallet 后重试。"

!ifdef UNINSTALLER
Section
    WriteUninstaller "$INSTDIR\Uninstall.exe"
SectionEnd

Section "Uninstall"
    SetShellVarContext current
    SetRegView 32
    SetOutPath "$TEMP"
    ; Never accept an arbitrary directory supplied to the uninstaller.
    StrCpy $INSTDIR "${ROOT}"
    ReadRegStr $0 HKCU "${KEY}" "DisplayVersion"
    StrCmp $0 "${VERSION}" 0 refused
    Delete "$INSTDIR\SSCPay Wallet.exe"
    IfFileExists "$INSTDIR\SSCPay Wallet.exe" busy
    ; Generated allowlist only. Never recursively delete user files or userData.
    !include "remove.nsh"
    Delete "$SMPROGRAMS\SSCPay Wallet.lnk"
    DeleteRegKey HKCU "${KEY}"
    Delete "$INSTDIR\Uninstall.exe"
    RMDir "$INSTDIR"
    Goto done
    busy:
        MessageBox MB_OK|MB_ICONSTOP "$(closeFirst)" /SD IDOK
    refused:
        SetErrorLevel 1
        Abort
    done:
SectionEnd
!else
Function .onInit
    SetShellVarContext current
    SetRegView 32
    StrCpy $INSTDIR "${ROOT}"
    ${IfNot} ${IsNativeAMD64}
    ${OrIfNot} ${AtLeastWin10}
        MessageBox MB_OK|MB_ICONSTOP "Windows 10/11 x64 required." /SD IDOK
        SetErrorLevel 1
        Abort
    ${EndIf}
    ReadRegStr $0 HKCU "${KEY}" "DisplayVersion"
    ${If} $0 != ""
        ${VersionCompare} "$0" "${VERSION}" $1
        ${If} $1 == 1
            MessageBox MB_OK|MB_ICONSTOP "A newer version of SSCPay Wallet is installed." /SD IDOK
            SetErrorLevel 1
            Abort
        ${EndIf}
    ${EndIf}
    IfFileExists "$INSTDIR\SSCPay Wallet.exe" 0 ready
    System::Call 'kernel32::CreateFileW(w "$INSTDIR\SSCPay Wallet.exe", i 0x40000000, i 0, p 0, i 3, i 0, p 0) p.r1'
    ${If} $1 == -1
        MessageBox MB_OK|MB_ICONSTOP "$(closeFirst)" /SD IDOK
        SetErrorLevel 1
        Abort
    ${EndIf}
    System::Call 'kernel32::CloseHandle(p r1)'
    ready:
FunctionEnd

Section "SSCPay Wallet"
    ClearErrors
    SetOutPath "$INSTDIR"
    IfErrors failed
    SetOverwrite on
    File /r "app\*.*"
    File "Uninstall.exe"
    IfErrors failed
    ClearErrors
    CreateShortcut "$SMPROGRAMS\SSCPay Wallet.lnk" "$INSTDIR\SSCPay Wallet.exe" "" "$INSTDIR\wallet.ico"
    WriteRegStr HKCU "${KEY}" "DisplayName" "${NAME}"
    WriteRegStr HKCU "${KEY}" "DisplayVersion" "${VERSION}"
    WriteRegStr HKCU "${KEY}" "Publisher" "SSCPay"
    WriteRegStr HKCU "${KEY}" "DisplayIcon" "$INSTDIR\wallet.ico"
    WriteRegStr HKCU "${KEY}" "InstallLocation" "$INSTDIR"
    WriteRegStr HKCU "${KEY}" "UninstallString" '"$INSTDIR\Uninstall.exe"'
    WriteRegStr HKCU "${KEY}" "QuietUninstallString" '"$INSTDIR\Uninstall.exe" /S'
    WriteRegDWORD HKCU "${KEY}" "NoModify" 1
    WriteRegDWORD HKCU "${KEY}" "NoRepair" 1
    IfErrors 0 done
    failed:
    SetErrorLevel 1
    Abort
    done:
SectionEnd
!endif
