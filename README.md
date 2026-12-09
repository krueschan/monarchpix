Single file image sharing app for sharing images semi-privately. Semi-privately, because it's public for anyone who knows the URL, but given the use of randomly created GUIDs in the URL, it should be hard to guess image URLs

Usage:
- adjust the settings (admin username and password, max upload size) at the top of index.php
- upload index.php to any PHP enabled web server of your choice
- load domain.com/serverpath/?admin=yes for the admin interface which allows you to upload, delete or deactivate images (deactivated images are not deleted but are not viewable either)
- the admin interface also shows the URLs for any images currently uploaded

Requirements:
- the php user needs to have write access to the server directory that the index.php is uploaded to
