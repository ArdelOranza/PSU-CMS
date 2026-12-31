# Database

`psu_cms_admin.sql` is the only database file for `plain-api/`, the admin panel and the public site. See the main [README](../README.md#set-up) for the setup commands.

It contains the tables, the roles and default settings, and some sample content. The two sample accounts that own that content are inactive and have no password.

**Importing replaces the tables.** Back up first if the database holds anything you want to keep.

## Updating a database you already have

Earlier copies of this file created most tables as `latin1`, so saving text such as `₱` failed with "Server Error". To convert an existing database without losing data, back it up, then run this query:

```sql
SELECT CONCAT('ALTER TABLE `', table_name, '` CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;')
FROM information_schema.tables
WHERE table_schema = 'psu_cms_admin' AND table_type = 'BASE TABLE';
```

Run `SET FOREIGN_KEY_CHECKS = 0;` and then the statements it lists, in the same session, with `psu_cms_admin` selected. Set `FOREIGN_KEY_CHECKS` back to `1` afterwards.

An existing database may also still have the old sample accounts active. Set them to inactive on the Users screen.
