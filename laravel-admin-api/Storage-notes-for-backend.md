# Picture storage note for the backend team
- Image files are saved on Laravel's public disk. `media.file_path` holds the path (`/storage/...`).
- News and events point to their picture with `cover_media_id`.
- `media_usages` (media_id, entity_type, entity_id) exists, but I found no use of it in the Laravel API.
- The API refuses to delete a picture that is still in use (news, events, college logos and headers, faculty photos, homepage items, theme previews, avatars, site logo).
- In the database, deleting a media row also deletes its media_usages rows.