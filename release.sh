#!/bin/bash
# Baut das Paket, legt es in releases/ und aktualisiert updates.xml für die Joomla-Updates
set -e
cd "$(dirname "$0")"
./build.sh > /dev/null
VERSION=$(grep -oP '(?<=<version>)[^<]+' pkg/pkg_mauticconnect.xml)
ZIP=pkg_mauticconnect_${VERSION}.zip
mkdir -p releases
cp "dist/$ZIP" releases/
cat > updates.xml <<XML
<?xml version="1.0" encoding="UTF-8"?>
<updates>
	<update>
		<name>Mautic Connect</name>
		<description>Verbindet Joomla mit Mautic</description>
		<element>pkg_mauticconnect</element>
		<type>package</type>
		<client>site</client>
		<version>${VERSION}</version>
		<infourl title="Mautic Connect">https://github.com/wrfleischer/mautic-connect-joomla</infourl>
		<downloads>
			<downloadurl type="full" format="zip">https://raw.githubusercontent.com/wrfleischer/mautic-connect-joomla/main/releases/${ZIP}</downloadurl>
		</downloads>
		<sha256>$(sha256sum "releases/$ZIP" | cut -d' ' -f1)</sha256>
		<tags><tag>stable</tag></tags>
		<php_minimum>8.1</php_minimum>
		<targetplatform name="joomla" version="(5\.[2-9]|6\.[0-9]+)" />
	</update>
</updates>
XML
echo "Version $VERSION liegt bereit. Jetzt committen und pushen."
