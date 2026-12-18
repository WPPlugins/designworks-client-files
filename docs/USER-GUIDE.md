# DesignWorks Client Files Free

## Set it up in WordPress

1. Go to **Plugins → Add New Plugin → Upload Plugin**. Choose the Client Files ZIP, select **Install Now**, then **Activate Plugin**.
2. Open **Client Files** in the left-hand WordPress menu. Check for a private storage message. If you see one, follow **Set up private storage** below before inviting anyone.
3. Under **Add a company**, enter the company name and choose a storage limit in MB. The starting value is **15,360 MB**, about 15 GB. Set it to something your hosting account can comfortably hold. Choose **Add company**.
4. Under **Give a client access**, enter the client's email address and select their company. Tick **Send a welcome email** if you want WordPress to send the link now. Choose **Save client access**.
5. Use **Open Client Files** to get the page link. Sign in with a test client account and upload a harmless file before you invite real clients. If the email address is new, WordPress makes a subscriber account. The client uses **Forgot password?** with their email address to set a password. An existing client can sign in with their current WordPress password.

Clients have one company workspace each. Everyone assigned to that company can see the company's shared files. To move a client, save their email against the new company. To take away their workspace access, use **Remove client access**. These actions keep the client's WordPress account and the company's files.

## Use it as a client

1. Open your Client Files link and choose **Sign in to Client Files**. Check the company name at the top.
2. Choose **Create folder** if you need a place for the files. Open the folder, select **Choose files**, select one or more files, then select **Upload**.
3. Use **Search this folder** to find an item by name. Use **List view** or **Thumbnail view** to change the display. Photos show as thumbnails. **Preview** opens a PDF or photo in a new tab. **Download** saves a copy.
4. To delete a file, choose **Move to recycle bin**. Open **Recycle bin** and choose **Restore** to put it back. You can also recycle empty folders. Files in the bin still use space. To free the space, choose **Delete permanently**, read the confirmation and select **Confirm deletion**.
5. If an upload hits the company's storage limit, files already accepted in that batch stay saved. Free space in the bin or ask the administrator to raise the limit. If there is still space and a large file fails, ask the administrator to check the website's upload settings. The host can limit each file and the combined size of a batch.

## Set up private storage

Client Files stores new uploads in encrypted pieces in the WordPress database. They have no public file address. WordPress checks which company the signed-in client belongs to before serving a preview or download. Your host needs PHP OpenSSL and must let WordPress write a small lock file in its uploads folder.

Ask your host to exclude the Client Files page and admin-post.php from page caching or CDN caching. Check that visiting a copied client file link in a signed-out browser shows no file.

If you upgraded from Client Files 1.0.0 or 1.0.1, keep its private storage folder. Existing uploads still use that folder. For 1.0.1, keep the access rules for its folder under WordPress uploads. For 1.0.0, keep the folder outside the public website and restore its original location or its configured private storage path.

## Back up or move this site

1. Back up the WordPress database and uploads. The database contains new files, their encryption key, company settings and access records. Keep any private storage folder used by 1.0.0 or 1.0.1, including its hidden files.
2. Before moving the site, pause uploads and take a final backup. Restore the database, uploads and any earlier private storage folder to the new host.
3. Complete the normal WordPress site move steps and review the caching exclusions on the new host.
4. Sign in as a test client. Open an existing file, upload one small file, and check the storage figure. Check that a client in another company cannot see that file.
5. Keep the old backup until you have verified the restore.

Deactivating the plugin keeps workspaces and files. If you want to remove all data, back it up first and ask your host to help remove the plugin's database data and private folder.
