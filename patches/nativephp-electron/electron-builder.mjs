import { execSync, spawn } from 'child_process';
import { existsSync } from 'fs';
import { dirname, join } from 'path';
import { fileURLToPath } from 'url';

const appUrl = process.env.APP_URL;
const appId = process.env.NATIVEPHP_APP_ID;
const appName = process.env.NATIVEPHP_APP_NAME;
const isBuilding = process.env.NATIVEPHP_BUILDING;
const appAuthor = process.env.NATIVEPHP_APP_AUTHOR;
const repositoryType = process.env.NATIVEPHP_REPOSITORY_TYPE || 'git';
const repositoryUrl = process.env.NATIVEPHP_REPOSITORY_URL;
const fileName = process.env.NATIVEPHP_APP_FILENAME;
const appVersion = process.env.NATIVEPHP_APP_VERSION;
const appCopyright = process.env.NATIVEPHP_APP_COPYRIGHT;
const deepLinkProtocol = process.env.NATIVEPHP_DEEPLINK_SCHEME;
const updaterEnabled = process.env.NATIVEPHP_UPDATER_ENABLED === 'true';
const deleteAppDataOnUninstall = process.env.NATIVEPHP_NSIS_DELETE_APP_DATA === 'true';

/*
 * On macOS, electron-builder NFD-normalises every name it writes to disk - the .app bundle,
 * the executable and each of the Electron helper apps - but it writes CFBundleName straight
 * from the product name, which reaches us composed (NFC). Electron locates its helper apps
 * by appending ' Helper (GPU).app' and friends to CFBundleName, so the two have to agree:
 * for a name like 'MUNĖ' they don't, and the app traps on launch before it can spawn a
 * single child process. Decomposing it ourselves puts CFBundleName in the same form as the
 * names on disk. NFD leaves ASCII names untouched, so this is a no-op for everyone else.
 *
 * https://github.com/NativePHP/desktop/issues/98
 */
const macBundleName = appName ? appName.normalize('NFD') : undefined;

// Azure signing configuration
const azureEndpoint = process.env.NATIVEPHP_AZURE_ENDPOINT;
const azureCertificateProfileName = process.env.NATIVEPHP_AZURE_CERTIFICATE_PROFILE_NAME;
const azureCodeSigningAccountName = process.env.NATIVEPHP_AZURE_CODE_SIGNING_ACCOUNT_NAME;
const azurePublisherName = process.env.NATIVEPHP_AZURE_PUBLISHER_NAME;

// Since we do not copy the php executable here, we only need these for building
const isWindows = process.argv.includes('--win');
const isLinux = process.argv.includes('--linux');
const isDarwin = process.argv.includes('--mac');

// Use the locally installed Electron distribution when packaging for the
// current host platform/architecture instead of downloading it from GitHub.
const projectDir = dirname(fileURLToPath(import.meta.url));
const localElectronDist = join(projectDir, 'node_modules', 'electron', 'dist');
const hostElectronPlatform = process.platform === 'win32' ? 'win32' : process.platform === 'darwin' ? 'darwin' : 'linux';
const hostElectronArch = process.arch === 'arm64' ? 'arm64' : 'x64';

let targetOs;

if (isWindows) {
    targetOs = 'win';
}

if (isLinux) {
    targetOs = 'linux';
}

if (isDarwin) {
    targetOs = 'mac';
}

/*
 * macOS 26 refuses notifications from apps whose code signing identifier does
 * not match their bundle identifier. electron-builder leaves an unsigned app
 * with Electron's linker signature when no Developer ID identity is available,
 * so fall back to an ad-hoc signature of the whole bundle. A real Developer ID
 * (keychain identity or CSC_LINK/CSC_NAME) keeps the normal signing path.
 */
function hasDeveloperIdIdentity() {
    if (!isDarwin) {
        return false;
    }

    try {
        return /Developer ID Application/.test(execSync('security find-identity -v -p codesigning', { encoding: 'utf8' }));
    } catch {
        return false;
    }
}

const adHocMacSigning =
    isDarwin &&
    !process.env.CSC_LINK &&
    !process.env.CSC_NAME &&
    (process.env.CSC_IDENTITY_AUTO_DISCOVERY === 'false' || !hasDeveloperIdIdentity());

let updaterConfig = {};

try {
    updaterConfig = process.env.NATIVEPHP_UPDATER_CONFIG;
    updaterConfig = JSON.parse(updaterConfig);
} catch {
    updaterConfig = {};
}

if (isBuilding) {
    console.log('  • updater config', updaterConfig);
}

export default {
    appId: appId,
    productName: appName,
    copyright: appCopyright,
    directories: {
        buildResources: 'build',
        output: isBuilding ? join(process.env.APP_PATH, 'nativephp', 'electron', 'dist') : undefined,
    },
    electronDist: (context) => {
        if (
            context?.platformName === hostElectronPlatform &&
            context?.arch === hostElectronArch &&
            existsSync(localElectronDist)
        ) {
            return localElectronDist;
        }

        return null;
    },
    files: [
        '!**/.vscode/*',
        '!src/*',
        '!dist/*',
        '!electron.vite.config.{js,ts,mjs,cjs}',
        '!{.eslintignore,.eslintrc.cjs,.prettierignore,.prettierrc.yaml,dev-app-update.yml,CHANGELOG.md,README.md}',
        '!{.env,.env.*,.npmrc,pnpm-lock.yaml}',
    ],
    beforePack: async (context) => {
        let arch = {
            1: 'x64',
            3: 'arm64',
        }[context.arch];

        if (arch === undefined) {
            console.error('Cannot build PHP for unsupported architecture');
            process.exit(1);
        }

        console.log(`  • building php binary - exec php.js --${targetOs} --${arch}`);

        // electron-builder copies NATIVEPHP_BUILD_PATH into the app as soon as this hook resolves,
        // so php.js has to have finished unzipping by then. Otherwise the app can ship without a
        // PHP binary, or with one left over from an earlier build. Rejecting fails the build.
        await new Promise((resolve, reject) => {
            const php = spawn(process.execPath, ['php.js', `--${targetOs}`, `--${arch}`], { stdio: 'inherit' });

            php.on('error', reject);
            php.on('close', (code, signal) => {
                if (code === 0) {
                    resolve();
                } else {
                    reject(new Error(`php.js failed (${signal ?? `exit code ${code}`})`));
                }
            });
        });
    },
    afterSign: 'build/notarize.js',
    // Static AppImage runtime: bundles the needed libraries and works without
    // system libfuse2 (fixes "FUSE missing" startup failures on modern distros).
    toolsets: {
        appimage: '1.0.3',
    },
    win: {
        executableName: fileName,
        ...(azureEndpoint && azureCertificateProfileName && azureCodeSigningAccountName
            ? {
                  azureSignOptions: {
                      publisherName: azurePublisherName,
                      endpoint: azureEndpoint,
                      certificateProfileName: azureCertificateProfileName,
                      codeSigningAccountName: azureCodeSigningAccountName,
                  },
              }
            : {}),
    },
    nsis: {
        artifactName: appName + '-${version}-setup.${ext}',
        shortcutName: '${productName}',
        uninstallDisplayName: '${productName}',
        createDesktopShortcut: 'always',
        deleteAppDataOnUninstall: deleteAppDataOnUninstall,
    },
    protocols: {
        name: deepLinkProtocol,
        schemes: [deepLinkProtocol],
    },
    mac: {
        ...(adHocMacSigning ? { identity: '-', hardenedRuntime: false } : {}),
        entitlementsInherit: 'build/entitlements.mac.plist',
        artifactName: appName + '-${version}-${arch}.${ext}',
        extendInfo: {
            ...(macBundleName ? { CFBundleName: macBundleName, CFBundleDisplayName: macBundleName } : {}),
            NSCameraUsageDescription: "Application requests access to the device's camera.",
            NSMicrophoneUsageDescription: "Application requests access to the device's microphone.",
            NSDocumentsFolderUsageDescription: "Application requests access to the user's Documents folder.",
            NSDownloadsFolderUsageDescription: "Application requests access to the user's Downloads folder.",
        },
    },
    dmg: {
        artifactName: appName + '-${version}-${arch}.${ext}',
    },
    linux: {
        target: ['AppImage', 'deb'],
        maintainer: appUrl,
        category: 'Network',
        syncDesktopName: true,
    },
    appImage: {
        artifactName: appName + '-${version}.${ext}',
    },
    npmRebuild: false,
    extraMetadata: {
        name: fileName,
        desktopName: `${fileName}.desktop`,
        homepage: appUrl,
        version: appVersion,
        author: appAuthor,
        ...(repositoryUrl ? { repository: { type: repositoryType, url: repositoryUrl } } : {}),
    },
    extraResources: [
        {
            from: process.env.NATIVEPHP_BUILD_PATH,
            to: 'build',
            filter: ['**/*', '!{.git}'],
        },
    ],
    extraFiles: [
        {
            from: join(process.env.APP_PATH, 'extras'),
            to: 'extras',
            filter: ['**/*'],
        },
    ],
    ...(updaterEnabled ? { publish: updaterConfig } : {}),
};
