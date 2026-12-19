# Darkroom User Comment research

- Darkroom Core & Pro 9.3 release notes: https://support.darkroomsoftware.com/portal/en/kb/articles/darkroom-core-pro-9-3-downloads-and-release-notes-12-8-2024
  - Darkroom added the ability to edit EXIF User Comment from Image Properties.
  - EXIF User Comment can be accessed using template text variables.
- Darkroom tagging page: https://darkroomsoftware.com/how-to-tag-find-photos/
  - Darkroom workflows embed identifiers into photo metadata.
- Windows metadata behavior reference: https://quickimagecomment.de/en/meta-data-windows-explorer.html
  - Windows Explorer photo comments are stored/read through image metadata tags, including EXIF Photo.UserComment and XMP exif UserComment; this is not a generic NTFS file attribute.

Conclusion: `%Photo.User Comment%` should be written as image metadata, specifically EXIF UserComment. PHP's native exif extension reads EXIF but does not write it; the PHP helper uses ExifTool for the write and exif_read_data() for verification.
