-- Safe to run repeatedly: unique sample slugs and INSERT IGNORE preserve edits.
-- Run only after schema.sql (fresh install) or phase2-products-categories.sql (existing install).
INSERT IGNORE INTO products
    (name,slug,sample_key,category_id,short_description,description,price,sale_price,currency,badge,
     image_path,gallery_images,download_path,file_name,file_size,license,compatibility,
     warranty,requirements,seo_title,meta_description,seo_keywords,image_alt,
     is_featured,status,availability,is_sample,is_active)
SELECT samples.name,samples.slug,samples.sample_key,c.id,
       'SAMPLE ONLY - Replace this placeholder copy before publishing.',
       'SAMPLE ONLY. No real product file is included. Edit this description and upload the actual deliverable before publishing.',
       samples.price,NULL,'USD','SAMPLE',NULL,NULL,NULL,NULL,0,
       'SAMPLE ONLY - Replace with the actual license before publishing.',
       'SAMPLE ONLY - Replace with actual software and version requirements.',
       'SAMPLE ONLY - Replace with the actual warranty terms.',
       'SAMPLE ONLY - Replace with installation and usage instructions.',
       CONCAT('SAMPLE - ',samples.name),
       'SAMPLE ONLY - Edit this SEO description before publishing.',
       samples.seo_keywords,
       'SAMPLE ONLY - Add accurate preview alt text after uploading an image.',
       0,'draft','coming_soon',1,0
FROM (
    SELECT 'Premium Sci-Fi Character Model' name,'sample-premium-sci-fi-character-model' slug,'sample-sci-fi-character' sample_key,'3d-characters' category_slug,49.00 price,'sample, sci-fi, 3D character' seo_keywords
    UNION ALL SELECT 'Luxury Modern Interior 3D Scene','sample-luxury-modern-interior-3d-scene','sample-luxury-interior','3d-rooms-interiors',79.00,'sample, interior, 3D scene'
    UNION ALL SELECT 'Cyberpunk City Environment Pack','sample-cyberpunk-city-environment-pack','sample-cyberpunk-city','environments-assets',59.00,'sample, cyberpunk, environment'
    UNION ALL SELECT 'Realistic PBR Texture Collection','sample-realistic-pbr-texture-collection','sample-pbr-textures','materials-textures',29.00,'sample, PBR, textures'
    UNION ALL SELECT 'Fantasy Warrior 3D Character','sample-fantasy-warrior-3d-character','sample-fantasy-warrior','3d-characters',45.00,'sample, fantasy, 3D character'
    UNION ALL SELECT 'Blender Lighting & Rendering Toolkit','sample-blender-lighting-rendering-toolkit','sample-blender-toolkit','software-plugins',35.00,'sample, Blender, lighting, rendering'
    UNION ALL SELECT 'Futuristic Gaming Room Asset Pack','sample-futuristic-gaming-room-asset-pack','sample-gaming-room','3d-rooms-interiors',52.00,'sample, gaming room, 3D assets'
    UNION ALL SELECT 'Premium Graphic Design Template Bundle','sample-premium-graphic-design-template-bundle','sample-graphic-template-bundle','graphic-templates',24.00,'sample, graphic design, templates'
) samples
JOIN categories c ON c.slug=samples.category_slug;
