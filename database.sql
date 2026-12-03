CREATE DATABASE IF NOT EXISTS milktea_ordering CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE milktea_ordering;

CREATE TABLE users (
  id INT AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(120) NOT NULL,
  email VARCHAR(190) NOT NULL UNIQUE,
  password VARCHAR(255) NOT NULL,
  role ENUM('customer','staff','admin') NOT NULL DEFAULT 'customer',
  active TINYINT(1) NOT NULL DEFAULT 1,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE products (
  id INT AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(120) NOT NULL,
  description VARCHAR(255) DEFAULT '',
  price DECIMAL(10,2) NOT NULL,
  active TINYINT(1) NOT NULL DEFAULT 1,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE ingredients (
  id INT AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(120) NOT NULL,
  unit VARCHAR(30) NOT NULL DEFAULT 'pcs',
  quantity DECIMAL(10,2) NOT NULL DEFAULT 0,
  low_stock_level DECIMAL(10,2) NOT NULL DEFAULT 5,
  updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
);

CREATE TABLE product_ingredients (
  product_id INT NOT NULL,
  ingredient_id INT NOT NULL,
  quantity_needed DECIMAL(10,2) NOT NULL,
  PRIMARY KEY(product_id, ingredient_id),
  FOREIGN KEY(product_id) REFERENCES products(id) ON DELETE CASCADE,
  FOREIGN KEY(ingredient_id) REFERENCES ingredients(id) ON DELETE RESTRICT
);

CREATE TABLE orders (
  id INT AUTO_INCREMENT PRIMARY KEY,
  user_id INT NOT NULL,
  order_number VARCHAR(30) NOT NULL UNIQUE,
  total DECIMAL(10,2) NOT NULL,
  status ENUM('pending','accepted','preparing','ready','completed','cancelled') NOT NULL DEFAULT 'pending',
  notes VARCHAR(255) DEFAULT '',
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  FOREIGN KEY(user_id) REFERENCES users(id)
);

CREATE TABLE order_items (
  id INT AUTO_INCREMENT PRIMARY KEY,
  order_id INT NOT NULL,
  product_id INT NOT NULL,
  product_name VARCHAR(120) NOT NULL,
  quantity INT NOT NULL,
  unit_price DECIMAL(10,2) NOT NULL,
  size VARCHAR(20) NOT NULL DEFAULT 'Medium',
  sugar_level VARCHAR(20) NOT NULL DEFAULT '100%',
  ice_level VARCHAR(20) NOT NULL DEFAULT 'Regular',
  toppings VARCHAR(255) DEFAULT '',
  FOREIGN KEY(order_id) REFERENCES orders(id) ON DELETE CASCADE,
  FOREIGN KEY(product_id) REFERENCES products(id)
);

CREATE TABLE stock_movements (
  id INT AUTO_INCREMENT PRIMARY KEY,
  ingredient_id INT NOT NULL,
  quantity_change DECIMAL(10,2) NOT NULL,
  reason VARCHAR(180) NOT NULL,
  order_id INT NULL,
  user_id INT NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY(ingredient_id) REFERENCES ingredients(id),
  FOREIGN KEY(order_id) REFERENCES orders(id) ON DELETE SET NULL,
  FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE SET NULL
);

-- Demo accounts. Change these passwords immediately after first login.
-- Passwords are generated with PHP password_hash() in the installer below if you use the default setup.
INSERT INTO users (name,email,password,role) VALUES
('System Administrator','admin@milktea.local','$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi','admin'),
('Shop Staff','staff@milktea.local','$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi','staff');

INSERT INTO products (name,description,price) VALUES
('Classic Milk Tea','Black tea, creamy milk and chewy pearls',89.00),
('Wintermelon Milk Tea','Sweet wintermelon with milk and pearls',99.00),
('Okinawa Milk Tea','Roasted brown sugar flavor',109.00),
('Taro Milk Tea','Creamy taro-flavored milk tea',109.00),
('Matcha Milk Tea','Japanese green tea with milk',119.00);

INSERT INTO ingredients (name,unit,quantity,low_stock_level) VALUES
('Milk Tea Base','ml',10000,1000),
('Tapioca Pearls','g',3000,500),
('Wintermelon Syrup','ml',2000,300),
('Okinawa Syrup','ml',2000,300),
('Taro Powder','g',1500,250),
('Matcha Powder','g',1000,200),
('Milk','ml',8000,1000),
('Cups','pcs',200,30);

-- Base recipe estimates per drink. Staff can edit stock quantities in the inventory screen.
INSERT INTO product_ingredients VALUES
(1,1,180),(1,2,50),(1,7,60),(1,8,1),
(2,1,150),(2,2,50),(2,3,30),(2,7,60),(2,8,1),
(3,1,160),(3,2,50),(3,4,30),(3,7,60),(3,8,1),
(4,1,150),(4,2,50),(4,5,25),(4,7,60),(4,8,1),
(5,1,150),(5,2,50),(5,6,10),(5,7,60),(5,8,1);
