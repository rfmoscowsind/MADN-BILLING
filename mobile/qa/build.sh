#!/bin/bash
set -eu
: "${TOOLS:?}" "${PLATFORM:?}" "${QA_BASE:?}" "${QA_CERT:?}" "${KEYSTORE:?}" "${SIGN_PASS:?}"
mkdir -p res/raw classes
cp "$QA_CERT" res/raw/qa.crt
printf 'package id.madn.portal.qa; class Endpoint { static final String BASE="%s"; }' "$QA_BASE" >Endpoint.java
"$TOOLS/aapt" package -f -M AndroidManifest.xml -S res -I "$PLATFORM" -F unsigned.apk
javac --release 8 -cp "$PLATFORM" -d classes Portal.java Endpoint.java
java -cp "$TOOLS/lib/d8.jar" com.android.tools.r8.D8 --min-api 26 --lib "$PLATFORM" classes/id/madn/portal/qa/*.class
"$TOOLS/aapt" add unsigned.apk classes.dex
"$TOOLS/zipalign" -f 4 unsigned.apk aligned.apk
java -jar "$TOOLS/lib/apksigner.jar" sign --ks "$KEYSTORE" --ks-pass env:SIGN_PASS --out MADN-QA.apk aligned.apk
java -jar "$TOOLS/lib/apksigner.jar" verify --verbose MADN-QA.apk
