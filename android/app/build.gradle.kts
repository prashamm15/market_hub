import java.util.Properties

plugins {
    id("com.android.application")
    id("kotlin-android")
    // The Flutter Gradle Plugin must be applied after the Android and Kotlin Gradle plugins.
    id("dev.flutter.flutter-gradle-plugin")
    id("com.google.gms.google-services")
}

// Release signing comes from android/key.properties, which is git-ignored (copy
// key.properties.example). Nothing secret is stored in this file.
val keystoreProperties = Properties().apply {
    val file = rootProject.file("key.properties")
    if (file.exists()) file.inputStream().use { load(it) }
}
val hasReleaseKey = keystoreProperties.getProperty("storeFile") != null

android {
    namespace = "com.example.market_hub_new"
    // Pinned explicitly instead of flutter.compileSdkVersion: this project's
    // Flutter SDK is a year+ old and defaults to 35, which falls outside
    // Google Play's "target API within 1 year of latest" requirement.
    compileSdk = 36
    ndkVersion = "27.0.12077973"

    compileOptions {
        sourceCompatibility = JavaVersion.VERSION_11
        targetCompatibility = JavaVersion.VERSION_11
    }

    kotlinOptions {
        jvmTarget = JavaVersion.VERSION_11.toString()
    }

    signingConfigs {
        if (hasReleaseKey) {
            create("release") {
                keyAlias = keystoreProperties.getProperty("keyAlias")
                keyPassword = keystoreProperties.getProperty("keyPassword")
                // Relative paths are relative to android/app; absolute paths work too.
                storeFile = file(keystoreProperties.getProperty("storeFile"))
                storePassword = keystoreProperties.getProperty("storePassword")
            }
        }
    }

    defaultConfig {
        applicationId = "com.markethub.metals"
        minSdk = 21
        targetSdk = 36
        versionCode = flutter.versionCode
        versionName = flutter.versionName
    }

    buildTypes {
        release {
            signingConfig = if (hasReleaseKey) {
                signingConfigs.getByName("release")
            } else {
                // Only used for test builds that opt in (see the check below).
                signingConfigs.getByName("debug")
            }
            isMinifyEnabled = true
            isShrinkResources = true
            proguardFiles(
                getDefaultProguardFile("proguard-android-optimize.txt"),
                "proguard-rules.pro"
            )
        }
    }
}

// A release build without the real key would be signed with the debug key. Such an
// APK cannot update an installed release build and cannot go to the Play Store, so
// refuse unless it was asked for on purpose:
//   flutter build apk --release -PallowDebugSigning=true
gradle.taskGraph.whenReady {
    val buildsRelease = allTasks.any {
        it.name.endsWith("Release") &&
            (it.name.startsWith("assemble") || it.name.startsWith("bundle") || it.name.startsWith("package"))
    }
    if (buildsRelease && !hasReleaseKey && !project.hasProperty("allowDebugSigning")) {
        throw GradleException(
            "android/key.properties was not found, so the release build cannot be signed. " +
                "Copy android/key.properties.example to android/key.properties and fill it in " +
                "(see README: Signing). For a throw-away test APK signed with the debug key, add " +
                "-PallowDebugSigning=true to the flutter build command."
        )
    }
}

flutter {
    source = "../.."
}
