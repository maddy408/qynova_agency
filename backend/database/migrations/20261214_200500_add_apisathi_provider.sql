-- Allow additional GST API providers (such as API Sathi) in gst_api_settings.
ALTER TABLE gst_api_settings
  MODIFY COLUMN provider VARCHAR(50) NOT NULL DEFAULT 'none';
